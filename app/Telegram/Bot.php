<?php

namespace App\Telegram;

use App\Enums\TransactionType;
use App\Models\Category;
use App\Models\TelegramUser;
use App\Models\Transaction;
use App\Models\User;
use App\Reports\ReportFormatter;
use App\Services\AccountService;
use App\Services\BudgetService;
use App\Services\ReportService;
use App\Services\Telegram\TelegramClient;
use App\Services\TransactionCsv;
use App\Services\TransactionService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Handles one Telegram update. Only allowlisted Telegram user IDs get past authorize().
 * The bot never executes shell commands; it only calls the transaction/report services.
 */
class Bot
{
    public const RATE_LIMIT_PER_MINUTE = 30;

    private const ACCOUNT_USAGE = "<code>/rekening tambah Jago 500rb</code> – rekening baru (saldo awal opsional)\n<code>/rekening saldo BCA 5jt</code> – atur saldo rekening sekarang\n<code>/rekening hapus Jago</code> – hapus rekening tanpa transaksi\n<code>/saldo</code> – lihat semua saldo (tersembunyi sampai ditekan)";

    /** How long /saldo stays visible after "Tampilkan". */
    public const BALANCE_REVEAL_SECONDS = 30;

    private int $chatId;

    public function __construct(
        private readonly TelegramClient $telegram,
        private readonly MessageParser $parser,
        private readonly TransactionService $transactions,
        private readonly ReportService $reports,
        private readonly ReportFormatter $formatter,
        private readonly BudgetService $budgets,
        private readonly AccountService $accounts,
        private readonly TransactionCsv $csv,
    ) {}

    public function handle(array $update): void
    {
        $callback = $update['callback_query'] ?? null;
        $message = $update['message'] ?? null;
        $from = $callback['from'] ?? $message['from'] ?? null;
        $chat = $callback['message']['chat'] ?? $message['chat'] ?? null;

        if ($from === null || $chat === null || ($message !== null && ! isset($message['text']))) {
            return; // stickers, photos, joins, ...
        }
        // Private chats only: in a group, financial replies would reach every member.
        if (($chat['type'] ?? null) !== 'private') {
            return;
        }
        $this->chatId = (int) $chat['id'];

        if (! config('services.telegram.public_demo') && ! in_array((int) $from['id'], config('services.telegram.allowed_ids'), true)) {
            // At most one denial reply per ID per hour, so strangers cannot flood the bot's outgoing queue.
            if (RateLimiter::attempt('telegram-denied:'.$from['id'], 1, fn () => true, 3600)) {
                Log::notice('Telegram access denied', ['telegram_id' => $from['id']]);
                $this->reply("⛔ Akses ditolak. ID Telegram Anda: <code>{$from['id']}</code>");
            }

            return;
        }

        $key = 'telegram:'.$from['id'];
        if (RateLimiter::tooManyAttempts($key, self::RATE_LIMIT_PER_MINUTE)) {
            if ($callback) {
                $this->telegram->answerCallbackQuery($callback['id'], 'Terlalu banyak permintaan, coba lagi sebentar.');
            }

            return;
        }
        RateLimiter::hit($key, 60);

        $tu = $this->resolveUser($from, $this->chatId);

        if ($callback !== null) {
            $this->telegram->answerCallbackQuery($callback['id']);
            $data = (string) ($callback['data'] ?? '');
            if (str_starts_with($data, 'bal:')) {
                $this->onBalanceButton($tu->user, $data, (int) ($callback['message']['message_id'] ?? 0));
            } else {
                $this->onCallback($tu, $data);
            }

            return;
        }

        $this->onText($tu, trim($message['text']));
    }

    // ---------------------------------------------------------------- routing

    private function onText(TelegramUser $tu, string $text): void
    {
        if (preg_match('/^\/(\w+)(?:@\w+)?(?:\s+(.*))?$/su', $text, $m)) {
            $this->onCommand($tu, strtolower($m[1]), trim($m[2] ?? ''));

            return;
        }

        if (in_array(mb_strtolower($text), ['batal', 'cancel'], true)) {
            $this->cancel($tu);

            return;
        }

        $awaiting = $tu->state['awaiting'] ?? null;
        if ($awaiting === 'amount') {
            $amount = $this->parser->parseAmount($text);
            if ($amount === null) {
                $this->reply('Nominal tidak valid. Tulis angka rupiah, misalnya <code>25000</code>, <code>25rb</code>, atau <code>1,5jt</code>. Ketik <code>batal</code> untuk membatalkan.');

                return;
            }
            $this->updateDraft($tu, ['amount' => $amount]);

            return;
        }
        if ($awaiting === 'category') {
            $type = TransactionType::from($tu->state['draft']['type']);
            $categoryId = $this->parser->parseCategory($text, $type);
            if ($categoryId === null) {
                $this->askCategory($type, 'Kategori tidak dikenal. Pilih salah satu:');

                return;
            }
            $this->updateDraft($tu, ['category_id' => $categoryId]);

            return;
        }
        if ($awaiting === 'account') {
            $accountId = $this->parser->parseAccount($text, $this->accounts->names($tu->user));
            if ($accountId === null) {
                $this->askAccount($tu->user, 'Rekening tidak dikenal. Pilih salah satu, atau ketuk ➕ Lainnya untuk menambah:');

                return;
            }
            $this->updateDraft($tu, ['account_id' => $accountId]);

            return;
        }
        if ($awaiting === 'account_name') {
            try {
                $account = $this->accounts->create($tu->user, $text);
            } catch (ValidationException $e) {
                $this->reply(e($e->validator->errors()->first()).' Tulis nama lain, atau ketik <code>batal</code>.');

                return;
            }
            $this->reply('✅ Rekening <b>'.e($account->name).'</b> ditambahkan.');
            $this->updateDraft($tu, ['account_id' => $account->id]);

            return;
        }

        $this->onFreeText($tu, $text);
    }

    private function onCommand(TelegramUser $tu, string $command, string $args): void
    {
        match ($command) {
            'start', 'help' => $this->reply($this->helpText()),
            'add' => $args === ''
                ? $this->reply("Tulis transaksinya, misalnya:\n<code>/add pengeluaran 25000 makan siang</code>\n<code>/add pemasukan 6,5jt gaji</code>")
                : $this->onFreeText($tu, $args, forceTransaction: true),
            'today' => $this->sendToday($tu->user),
            'week' => $this->sendWeek($tu->user, $args === '' ? $this->reports->currentWeek() : $this->weekArg($args)),
            'month' => $this->sendMonth($tu->user, $args === '' ? CarbonImmutable::today()->format('Y-m') : $args),
            'balance', 'saldo' => $this->sendBalance($tu->user),
            'rekening', 'akun' => $this->onAccount($tu->user, $args),
            'history' => $this->sendHistory($tu->user, max(1, (int) ($args ?: 1))),
            'export' => $this->sendExport($tu->user, trim($args)),
            'categories' => $this->sendCategories(),
            'budget' => $this->onBudget($tu->user, $args),
            'report' => $this->sendReport($tu->user, $args),
            'ubah', 'edit' => $this->startEdit($tu, $args),
            'hapus', 'delete' => $this->startDelete($tu, $args),
            'batal', 'cancel' => $this->cancel($tu),
            default => $this->reply('Perintah tidak dikenal. Ketik /help.'),
        };
    }

    private function onFreeText(TelegramUser $tu, string $text, bool $forceTransaction = false): void
    {
        $parsed = $this->parser->parse($text, null, $this->accounts->names($tu->user));

        if ($parsed->intent === 'query' && ! $forceTransaction) {
            match ($parsed->period) {
                'today' => $this->sendToday($tu->user),
                'month' => $this->sendMonth($tu->user, $parsed->month),
                'balance' => $this->sendBalance($tu->user),
                default => $this->sendWeek($tu->user, $parsed->week),
            };

            return;
        }

        if ($parsed->isEmptyTransaction()) {
            $this->reply("Maaf, saya belum mengerti. Contoh:\n<code>Pengeluaran 25000 makan siang kategori makanan</code>\n<code>Berapa pengeluaran saya minggu ini?</code>\n\nKetik /help untuk semua perintah.");

            return;
        }

        $this->saveState($tu, [
            'mode' => 'create',
            'draft' => [
                'type' => $parsed->type?->value,
                'amount' => $parsed->amount,
                'category_id' => $parsed->categoryId,
                'account_id' => $parsed->accountId,
                'transaction_date' => ($parsed->date ?? CarbonImmutable::today())->toDateString(),
                'description' => $parsed->description,
            ],
        ]);

        if ($parsed->amountInvalid) {
            $this->reply('Nominal tidak valid: harus bilangan bulat rupiah lebih dari 0.');
        }

        $this->advance($tu);
    }

    private function onCallback(TelegramUser $tu, string $data): void
    {
        $state = $tu->state;
        if ($state === null) {
            $this->reply('Tidak ada transaksi yang menunggu konfirmasi.');

            return;
        }

        if ($data === 'cancel') {
            $this->cancel($tu);
        } elseif (str_starts_with($data, 'ok:') && ($state['awaiting'] ?? null) === 'confirm') {
            // The nonce ties the button to the prompt it was shown with; older "Simpan" buttons are ignored.
            if (! hash_equals((string) ($state['nonce'] ?? ''), substr($data, 3))) {
                $this->reply('Tombol ini sudah kedaluwarsa. Gunakan konfirmasi terbaru.');

                return;
            }
            $this->commit($tu);
        } elseif (str_starts_with($data, 'type:') && TransactionType::tryFrom(substr($data, 5))) {
            $this->updateDraft($tu, ['type' => substr($data, 5), 'category_id' => null]);
        } elseif (str_starts_with($data, 'cat:') && ctype_digit(substr($data, 4))) {
            $this->updateDraft($tu, ['category_id' => (int) substr($data, 4)]);
        } elseif ($data === 'acc:new' && ($state['awaiting'] ?? null) === 'account') {
            $this->saveState($tu, [...$state, 'awaiting' => 'account_name']);
            $this->reply('Tulis nama rekening baru, misalnya <code>Jago</code> atau <code>SeaBank</code>. Ketik <code>batal</code> untuk membatalkan.');
        } elseif (str_starts_with($data, 'acc:') && ctype_digit(substr($data, 4)) && ($state['awaiting'] ?? null) === 'account') {
            $id = (int) substr($data, 4);
            if (array_key_exists($id, $this->accounts->names($tu->user))) {
                $this->updateDraft($tu, ['account_id' => $id]);
            }
        }
    }

    // ---------------------------------------------------------------- draft flow

    private function updateDraft(TelegramUser $tu, array $changes): void
    {
        $state = $tu->state;
        $state['draft'] = [...$state['draft'], ...$changes];
        $this->saveState($tu, $state);
        $this->advance($tu);
    }

    /** Ask for the next missing field, or for confirmation when complete. */
    private function advance(TelegramUser $tu): void
    {
        $state = $tu->state;
        $d = $state['draft'];

        if ($state['mode'] === 'create') {
            if ($d['type'] === null) {
                $this->saveState($tu, [...$state, 'awaiting' => 'type']);
                $this->reply('Ini pemasukan atau pengeluaran?', TelegramClient::keyboard([[
                    ['text' => '💰 Pemasukan', 'callback_data' => 'type:income'],
                    ['text' => '💸 Pengeluaran', 'callback_data' => 'type:expense'],
                ]]));

                return;
            }
            if ($d['amount'] === null) {
                $this->saveState($tu, [...$state, 'awaiting' => 'amount']);
                $this->reply('Berapa nominalnya? (contoh: <code>25000</code>, <code>25rb</code>, <code>1,5jt</code>)');

                return;
            }
            if ($d['category_id'] === null) {
                $this->saveState($tu, [...$state, 'awaiting' => 'category']);
                $this->askCategory(TransactionType::from($d['type']), 'Kategorinya apa?');

                return;
            }
        }

        if (in_array($state['mode'], ['create', 'edit'], true) && ($d['account_id'] ?? null) === null) {
            $this->saveState($tu, [...$state, 'awaiting' => 'account']);
            $this->askAccount($tu->user, ($d['type'] ?? null) === 'income' ? 'Masuk ke rekening mana?' : 'Dibayar dari rekening mana?');

            return;
        }

        $nonce = Str::random(12);
        $this->saveState($tu, [...$state, 'awaiting' => 'confirm', 'nonce' => $nonce]);
        $this->reply($this->confirmText($tu, $state), TelegramClient::keyboard([[
            ['text' => '✅ Simpan', 'callback_data' => "ok:{$nonce}"],
            ['text' => '❌ Batal', 'callback_data' => 'cancel'],
        ]]));
    }

    private function confirmText(TelegramUser $tu, array $state): string
    {
        if ($state['mode'] === 'delete') {
            $tx = $this->transactions->find($tu->user, $state['transaction_id']);

            return "Hapus transaksi ini?\n\n".$this->describe($tx);
        }

        $d = $state['draft'];
        $type = TransactionType::from($d['type']);
        $category = Category::find($d['category_id']);
        $title = $state['mode'] === 'edit' ? "Simpan perubahan transaksi #{$state['transaction_id']}?" : 'Simpan transaksi ini?';

        return implode("\n", [
            "<b>{$title}</b>",
            '',
            'Jenis: '.$type->label(),
            'Nominal: <b>'.ReportFormatter::rupiah((int) $d['amount']).'</b>',
            'Kategori: '.e($category?->name ?? '-'),
            'Rekening: '.e($this->accounts->names($tu->user)[$d['account_id'] ?? 0] ?? '-'),
            'Tanggal: '.ReportFormatter::date(CarbonImmutable::parse($d['transaction_date']), 'l, j M Y'),
            'Keterangan: '.e($d['description'] ?? '-'),
        ]);
    }

    private function commit(TelegramUser $tu): void
    {
        $state = $tu->state;
        $this->saveState($tu, null); // a second tap on "Simpan" must not save twice

        try {
            if ($state['mode'] === 'delete') {
                $tx = $this->transactions->find($tu->user, $state['transaction_id']);
                $this->transactions->delete($tu->user, $tx);
                $this->reply("🗑 Transaksi #{$tx->id} dihapus.");

                return;
            }

            if ($state['mode'] === 'edit') {
                $tx = $this->transactions->find($tu->user, $state['transaction_id']);
                $oldMonth = $tx->transaction_date->format('Y-m');
                $tx = $this->transactions->update($tu->user, $tx, $state['draft']);
                $this->reply("✏️ Transaksi diperbarui.\n\n".$this->describe($tx));
                $this->sendBudgetAlerts($tu->user, [$oldMonth, $tx->transaction_date->format('Y-m')]);

                return;
            }

            $tx = $this->transactions->create($tu->user, [...$state['draft'], 'source' => 'telegram']);
            $this->reply("✅ Tersimpan.\n\n".$this->describe($tx));
            $this->sendBudgetAlerts($tu->user, [$tx->transaction_date->format('Y-m')]);
        } catch (ValidationException $e) {
            $this->reply("Gagal menyimpan:\n• ".e(implode("\n• ", $e->validator->errors()->all())));
        } catch (ModelNotFoundException|AuthorizationException) {
            $this->reply('Transaksi tidak ditemukan.');
        }
    }

    private function cancel(TelegramUser $tu): void
    {
        $this->saveState($tu, null);
        $this->reply('Dibatalkan.');
    }

    private function startEdit(TelegramUser $tu, string $args): void
    {
        if (! preg_match('/^#?(\d+)\s+(.+)$/su', $args, $m)) {
            $this->reply("Format: <code>/ubah &lt;id&gt; &lt;perubahan&gt;</code>\nContoh: <code>/ubah 12 30000</code>, <code>/ubah 12 kategori transportasi</code>, <code>/ubah 12 tgl 1/12</code>\nID ada di /history.");

            return;
        }

        $tx = $this->findOrReply($tu->user, (int) $m[1]);
        if ($tx === null) {
            return;
        }

        $parsed = $this->parser->parse($m[2], null, $this->accounts->names($tu->user));
        if ($parsed->amountInvalid) {
            $this->reply('Nominal tidak valid: harus bilangan bulat rupiah lebih dari 0.');

            return;
        }

        $changes = array_filter([
            'type' => $parsed->type?->value,
            'amount' => $parsed->amount,
            'category_id' => $parsed->categoryId,
            'account_id' => $parsed->accountId,
            'transaction_date' => $parsed->date?->toDateString(),
            'description' => $parsed->description,
        ], fn ($v) => $v !== null);

        if ($changes === []) {
            $this->reply('Tidak ada perubahan yang dikenali.');

            return;
        }

        $this->saveState($tu, [
            'mode' => 'edit',
            'transaction_id' => $tx->id,
            'draft' => [
                'type' => $tx->type->value,
                'amount' => $tx->amount,
                'category_id' => $tx->category_id,
                'account_id' => $tx->account_id,
                'transaction_date' => $tx->transaction_date->toDateString(),
                'description' => $tx->description,
                ...$changes,
            ],
        ]);
        $this->advance($tu);
    }

    private function startDelete(TelegramUser $tu, string $args): void
    {
        if (! preg_match('/^#?(\d+)$/', $args, $m)) {
            $this->reply('Format: <code>/hapus &lt;id&gt;</code>. ID ada di /history.');

            return;
        }
        $tx = $this->findOrReply($tu->user, (int) $m[1]);
        if ($tx === null) {
            return;
        }

        $this->saveState($tu, ['mode' => 'delete', 'transaction_id' => $tx->id, 'draft' => []]);
        $this->advance($tu);
    }

    private function askCategory(TransactionType $type, string $question): void
    {
        $buttons = Category::where(['type' => $type, 'is_active' => true])->orderBy('id')->get()
            ->map(fn (Category $c) => ['text' => $c->name, 'callback_data' => "cat:{$c->id}"])
            ->chunk(3)->map(fn ($row) => $row->values()->all())->values()->all();

        $this->reply($question, TelegramClient::keyboard($buttons));
    }

    private function askAccount(User $user, string $question): void
    {
        $buttons = collect($this->accounts->names($user))
            ->map(fn (string $name, int $id) => ['text' => $name, 'callback_data' => "acc:{$id}"])
            ->values()->chunk(3)->map(fn ($row) => $row->values()->all())->values()->all();
        $buttons[] = [['text' => '➕ Lainnya', 'callback_data' => 'acc:new']];

        $this->reply($question, TelegramClient::keyboard($buttons));
    }

    // ---------------------------------------------------------------- accounts

    /**
     * /rekening                      balances (same as /saldo)
     * /rekening tambah Jago [saldo]  new account, optionally with its current balance
     * /rekening saldo BCA 5jt        set the account's balance to this amount now
     * /rekening hapus Jago           remove an account that has no transactions
     */
    private function onAccount(User $user, string $args): void
    {
        if ($args === '') {
            $names = $this->accounts->names($user);
            $this->reply('<b>Rekening</b>: '.e(implode(', ', $names)).".\n\n".self::ACCOUNT_USAGE);

            return;
        }
        if (! preg_match('/^(tambah|add|saldo|hapus|delete)\s+(.+)$/isu', $args, $m)) {
            $this->reply("Format:\n".self::ACCOUNT_USAGE);

            return;
        }

        $action = mb_strtolower($m[1]);
        [$name, $amount] = $this->splitNameAndAmount(trim($m[2]));

        try {
            if (in_array($action, ['tambah', 'add'], true)) {
                $account = $this->accounts->create($user, $name, $amount ?? 0);
                $this->reply('✅ Rekening <b>'.e($account->name).'</b> ditambahkan, saldo '.ReportFormatter::rupiah($account->opening_balance).'.');

                return;
            }

            $account = $this->accounts->findByName($user, $name);
            if ($account === null) {
                $this->reply('Rekening <b>'.e($name).'</b> tidak ditemukan. Lihat /saldo.');

                return;
            }

            if (in_array($action, ['hapus', 'delete'], true)) {
                $this->accounts->delete($user, $account);
                $this->reply('🗑 Rekening <b>'.e($account->name).'</b> dihapus.');

                return;
            }

            if ($amount === null) {
                $this->reply('Tulis saldonya, misalnya <code>/rekening saldo '.e($account->name).' 5jt</code>.');

                return;
            }
            $this->accounts->setBalance($user, $account, $amount);
            $this->reply('✅ Saldo <b>'.e($account->name).'</b> diatur ke <b>'.ReportFormatter::rupiah($amount).'</b>.');
        } catch (ValidationException $e) {
            $this->reply(e($e->validator->errors()->first()));
        }
    }

    /** "Jago 500rb" → ["Jago", 500000]; "Jago" → ["Jago", null]. */
    private function splitNameAndAmount(string $text): array
    {
        $parts = preg_split('/\s+/u', $text);
        if (count($parts) > 1) {
            $last = array_pop($parts);
            $amount = $last === '0' ? 0 : $this->parser->parseAmount($last);
            if ($amount !== null) {
                return [implode(' ', $parts), $amount];
            }
        }

        return [$text, null];
    }

    // ---------------------------------------------------------------- budgets

    /**
     * /budget                      status this month
     * /budget [yyyy-mm] 5jt        overall budget
     * /budget [yyyy-mm] makanan 1,5jt
     * /budget [yyyy-mm] hapus [makanan]
     */
    private function onBudget(User $user, string $args): void
    {
        $month = CarbonImmutable::today()->format('Y-m');
        if (preg_match('/^(\d{4}-(?:0[1-9]|1[0-2]))(?:\s+|$)(.*)$/su', $args, $m)) {
            [$month, $args] = [$m[1], trim($m[2])];
        }

        if ($args === '') {
            $this->sendBudgetStatus($user, $month);

            return;
        }

        $remove = (bool) preg_match('/^(hapus|delete)\b\s*(.*)$/iu', $args, $rm);
        $rest = $remove ? trim($rm[2]) : $args;
        $categoryId = $this->parser->parseCategory($rest, TransactionType::Expense);
        $amount = $this->parser->parseAmount($rest);

        // Anything left besides an amount must be a known expense category.
        $leftover = trim(preg_replace('/[\d.,]+\s*(rb|ribu|k|jt|juta)?|rp\.?/iu', '', $rest));
        if ($categoryId === null && $leftover !== '') {
            $this->reply('Kategori pengeluaran tidak dikenal. Lihat /categories.');

            return;
        }

        $label = $categoryId ? e(Category::find($categoryId)->name) : 'total';

        if ($remove) {
            $removed = $this->budgets->remove($user, $month, $categoryId);
            $this->reply($removed ? "Budget {$label} {$month} dihapus." : "Tidak ada budget {$label} untuk {$month}.");

            return;
        }

        if ($amount === null) {
            $this->reply("Format:\n<code>/budget 5jt</code> – budget total bulan ini\n<code>/budget makanan 1,5jt</code> – budget per kategori\n<code>/budget 2027-01 5jt</code> – bulan tertentu\n<code>/budget hapus makanan</code> – hapus budget");

            return;
        }

        try {
            $this->budgets->set($user, $month, $amount, $categoryId);
        } catch (ValidationException $e) {
            $this->reply("Gagal menyimpan budget:\n• ".e(implode("\n• ", $e->validator->errors()->all())));

            return;
        }

        $this->reply('✅ Budget '.$label.' '.$month.' diatur ke <b>'.ReportFormatter::rupiah($amount).'</b>.');
        $this->sendBudgetStatus($user, $month);
        $this->sendBudgetAlerts($user, [$month]);
    }

    private function sendBudgetStatus(User $user, string $month): void
    {
        $title = ucfirst(CarbonImmutable::createFromFormat('!Y-m', $month)->locale('id')->translatedFormat('F Y'));
        $rows = $this->budgets->status($user, $month);
        if ($rows->isEmpty()) {
            $this->reply("Belum ada budget untuk {$title}.\nAtur dengan <code>/budget 5jt</code> atau <code>/budget makanan 1,5jt</code>.");

            return;
        }

        $lines = ["<b>Budget {$title}</b>", ''];
        foreach ($rows as $r) {
            $bar = str_repeat('▓', min(10, intdiv($r['percent'], 10))).str_repeat('░', max(0, 10 - intdiv($r['percent'], 10)));
            $flag = $r['percent'] >= 100 ? ' 🚨' : ($r['percent'] >= 80 ? ' ⚠️' : '');
            $lines[] = '<b>'.e($r['label']).'</b>'.$flag;
            $lines[] = $bar.' '.$r['percent'].'%';
            $lines[] = ReportFormatter::rupiah($r['spent']).' / '.ReportFormatter::rupiah($r['budget']->amount)
                .($r['remaining'] >= 0 ? ' · sisa '.ReportFormatter::rupiah($r['remaining']) : ' · lebih '.ReportFormatter::rupiah(-$r['remaining']));
            $lines[] = '';
        }

        $this->reply(rtrim(implode("\n", $lines)));
    }

    /** @param  list<string>  $months */
    private function sendBudgetAlerts(User $user, array $months): void
    {
        // Each alert is recorded only once its message is delivered, so a failed send is retried next time.
        foreach ($this->budgets->pendingNotifications($user, $months) as ['text' => $text, 'record' => $record]) {
            $this->reply($text);
            $record();
        }
    }

    // ---------------------------------------------------------------- read-only replies

    private function sendToday(User $user): void
    {
        $today = CarbonImmutable::today();
        $s = $this->reports->summarize($user, 'Hari ini', $today, $today);
        $items = $this->transactions->query($user, ['date_from' => $today->toDateString(), 'date_to' => $today->toDateString()])
            ->with('category')->limit(30)->get();

        $lines = [
            '<b>Hari ini — '.ReportFormatter::date($today, 'l, j M Y').'</b>',
            '💰 Pemasukan: <b>'.ReportFormatter::rupiah($s->income).'</b>',
            '💸 Pengeluaran: <b>'.ReportFormatter::rupiah($s->expense).'</b>',
            '📊 Bersih: <b>'.ReportFormatter::rupiah($s->net()).'</b>',
        ];
        $lines[] = '';
        $lines[] = $items->isEmpty() ? 'Belum ada transaksi hari ini.' : $items->map(fn (Transaction $t) => $this->line($t))->implode("\n");

        $this->reply(implode("\n", $lines));
    }

    private function sendWeek(User $user, ?int $week): void
    {
        if ($week === null) {
            $this->reply('Nomor minggu tidak valid. Contoh: <code>/week 1</code>');

            return;
        }
        $this->reply($this->formatter->format($this->reports->weekly($user, $week)));
    }

    private function sendMonth(User $user, ?string $month): void
    {
        if ($month === null || ! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            $this->reply('Format bulan: <code>/month 2026-12</code>');

            return;
        }
        $this->reply($this->formatter->format($this->reports->monthly($user, $month)));
    }

    private function sendReport(User $user, string $args): void
    {
        if (preg_match('/^\d{4}-\d{2}$/', $args)) {
            $this->sendMonth($user, $args);

            return;
        }
        $this->sendWeek($user, $args === '' ? $this->reports->currentWeek() - 1 : $this->weekArg($args));
    }

    /** Balances are sensitive and chat history is not end-to-end encrypted: show them only on request, briefly. */
    private function sendBalance(User $user): void
    {
        $this->reply($this->maskedBalanceText(), TelegramClient::keyboard([[['text' => '👁 Tampilkan', 'callback_data' => 'bal:show']]]));
    }

    private function maskedBalanceText(): string
    {
        return "<b>Saldo</b>\n\n🔒 Disembunyikan. Tekan tombol untuk melihat; otomatis tersembunyi lagi setelah ".self::BALANCE_REVEAL_SECONDS.' detik.';
    }

    private function onBalanceButton(User $user, string $data, int $messageId): void
    {
        if ($messageId === 0) {
            return;
        }

        if ($data === 'bal:show') {
            $this->telegram->editMessageText($this->chatId, $messageId, $this->balanceText($user),
                TelegramClient::keyboard([[['text' => '🙈 Sembunyikan', 'callback_data' => 'bal:hide']]]));
            DB::table('balance_reveals')->upsert(
                [['chat_id' => $this->chatId, 'message_id' => $messageId, 'hide_at' => now()->addSeconds(self::BALANCE_REVEAL_SECONDS)->toIso8601String()]],
                ['chat_id', 'message_id'], ['hide_at'],
            );
        } elseif ($data === 'bal:hide') {
            $this->telegram->editMessageText($this->chatId, $messageId, $this->maskedBalanceText(),
                TelegramClient::keyboard([[['text' => '👁 Tampilkan', 'callback_data' => 'bal:show']]]));
            DB::table('balance_reveals')->where(['chat_id' => $this->chatId, 'message_id' => $messageId])->delete();
        }
    }

    /** Re-mask every revealed balance whose time is up. Called by the poll loop. */
    public function hideExpiredBalances(): int
    {
        $due = DB::table('balance_reveals')->where('hide_at', '<=', now()->toIso8601String())->get();
        foreach ($due as $row) {
            try {
                $this->telegram->editMessageText($row->chat_id, $row->message_id, $this->maskedBalanceText(),
                    TelegramClient::keyboard([[['text' => '👁 Tampilkan', 'callback_data' => 'bal:show']]]));
            } catch (\Throwable $e) {
                // Message deleted by the user or already masked: nothing left to hide.
                Log::info('Could not re-mask balance message', ['error' => $e->getMessage()]);
            }
            DB::table('balance_reveals')->where('id', $row->id)->delete();
        }

        return $due->count();
    }

    /** Seconds until the next revealed balance must be hidden, or null if none are showing. */
    public function secondsUntilNextHide(): ?int
    {
        $next = DB::table('balance_reveals')->min('hide_at');

        return $next === null ? null : max(0, (int) ceil(now()->diffInSeconds(CarbonImmutable::parse($next), false)));
    }

    private function balanceText(User $user): string
    {
        $b = $this->accounts->balances($user);
        $month = $this->reports->monthly($user, CarbonImmutable::today()->format('Y-m'))->current;

        $lines = ['<b>Saldo</b>', ''];
        foreach ($b['accounts'] as $row) {
            $lines[] = '🏦 '.e($row['account']->name).': <b>'.ReportFormatter::rupiah($row['balance']).'</b>';
        }
        if ($b['unassigned'] !== null) {
            $lines[] = '❔ Tanpa rekening: '.ReportFormatter::rupiah($b['unassigned']);
        }
        $lines[] = '';
        $lines[] = 'Total: <b>'.ReportFormatter::rupiah($b['total']).'</b>';
        $lines[] = 'Arus kas bulan ini ('.e($month->label).'): '.ReportFormatter::rupiah($month->net());
        $lines[] = '';
        $lines[] = 'Atur saldo: <code>/rekening saldo BCA 5jt</code> · Rekening baru: <code>/rekening tambah Jago</code>';
        $lines[] = '🔒 Tersembunyi lagi dalam '.self::BALANCE_REVEAL_SECONDS.' detik.';

        return implode("\n", $lines);
    }

    private function sendHistory(User $user, int $page): void
    {
        $result = $this->transactions->paginate($user, [], perPage: 10, page: $page);
        if ($result->isEmpty()) {
            $this->reply($page === 1 ? 'Belum ada transaksi.' : 'Halaman kosong.');

            return;
        }

        $lines = ["<b>Riwayat</b> (halaman {$result->currentPage()}/{$result->lastPage()})", ''];
        foreach ($result->items() as $tx) {
            $lines[] = $this->line($tx);
        }
        $lines[] = '';
        if ($result->hasMorePages()) {
            $lines[] = 'Berikutnya: /history '.($page + 1);
        }
        $lines[] = 'Ubah: <code>/ubah &lt;id&gt; …</code> · Hapus: <code>/hapus &lt;id&gt;</code>';

        $this->reply(implode("\n", $lines));
    }

    private function sendExport(User $user, string $arg): void
    {
        $arg = mb_strtolower($arg);
        $month = $arg === '' ? CarbonImmutable::today()->format('Y-m') : ($arg === 'all' ? null : $arg);

        if ($month !== null && ! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            $this->reply('Pakai: <code>/export</code> (bulan ini), <code>/export 2026-11</code>, atau <code>/export all</code>.');

            return;
        }

        ['csv' => $csv, 'rows' => $rows] = $this->csv->build($user, $month);
        if ($rows === 0) {
            $this->reply('Tidak ada transaksi'.($month ? " untuk {$month}" : '').'.');

            return;
        }

        $this->telegram->sendDocument($this->chatId, 'transaksi-'.($month ?? 'semua').'.csv', $csv, "{$rows} transaksi");
    }

    private function sendCategories(): void
    {
        $lines = [];
        foreach (TransactionType::cases() as $type) {
            $names = Category::where(['type' => $type, 'is_active' => true])->orderBy('id')->pluck('name');
            $lines[] = '<b>'.$type->label().'</b>: '.e($names->implode(', '));
        }
        $this->reply(implode("\n", $lines));
    }

    private function helpText(): string
    {
        $demo = config('services.telegram.public_demo')
            ? "🧪 <b>Mode demo</b>: semua data dihapus setiap hari pukul 00:00 WIB. Jangan masukkan data keuangan asli.\n\n"
            : '';

        return $demo.<<<'HTML'
        <b>Pencatat Keuangan</b>

        Tulis transaksi dengan bahasa biasa:
        <code>Pengeluaran 25000 makan siang kategori makanan dari bca</code>
        <code>Pemasukan 6500000 gaji ke mandiri</code>
        <code>Pengeluaran 50rb bensin kemarin shopee</code>
        <code>Pengeluaran 1,2jt listrik tgl 1/12</code>
        Kalau rekening tidak disebut, bot akan menanyakan.

        Atau bertanya:
        <code>Berapa pengeluaran saya minggu ini?</code>
        <code>Berikan laporan WEEK 01</code>

        Perintah:
        /add – catat transaksi
        /today – ringkasan hari ini
        /week [n] – laporan minggu ini / WEEK n
        /month [yyyy-mm] – laporan bulanan
        /saldo – saldo semua rekening
        /rekening – tambah rekening / atur saldo
        /history [hal] – riwayat transaksi
        /export [yyyy-mm | all] – unduh CSV
        /ubah &lt;id&gt; … – ubah transaksi
        /hapus &lt;id&gt; – hapus transaksi
        /categories – daftar kategori
        /budget – budget bulanan
        /report [n | yyyy-mm] – laporan (default: minggu lalu)
        /batal – batalkan input
        HTML;
    }

    // ---------------------------------------------------------------- helpers

    private function describe(Transaction $tx): string
    {
        $tx->loadMissing('category', 'weeklyPeriod', 'account');

        return implode("\n", [
            "#{$tx->id} · ".$tx->type->label().' · <b>'.ReportFormatter::rupiah($tx->amount).'</b>',
            'Kategori: '.e($tx->category->name),
            'Rekening: '.e($tx->account?->name ?? '-'),
            'Tanggal: '.ReportFormatter::date($tx->transaction_date, 'l, j M Y').' ('.$tx->weeklyPeriod->label().')',
            'Keterangan: '.e($tx->description ?? '-'),
        ]);
    }

    private function line(Transaction $tx): string
    {
        $sign = $tx->type === TransactionType::Expense ? '-' : '+';

        return "<code>#{$tx->id}</code> ".ReportFormatter::date($tx->transaction_date, 'j M').' · '
            .e($tx->category->name).($tx->account ? ' ('.e($tx->account->name).')' : '').' · '.$sign.ReportFormatter::rupiah($tx->amount)
            .($tx->description ? ' · '.e(Str::limit($tx->description, 40)) : '');
    }

    private function findOrReply(User $user, int $id): ?Transaction
    {
        try {
            return $this->transactions->find($user, $id);
        } catch (ModelNotFoundException) {
            $this->reply("Transaksi #{$id} tidak ditemukan.");

            return null;
        }
    }

    private function weekArg(string $args): ?int
    {
        return preg_match('/^(?:week\s*)?(-?\d{1,3})$/i', trim($args), $m) ? (int) $m[1] : null;
    }

    private function resolveUser(array $from, int $chatId): TelegramUser
    {
        return DB::transaction(function () use ($from, $chatId) {
            $tu = TelegramUser::with('user')->where('telegram_id', $from['id'])->first();
            if ($tu === null) {
                $user = User::create([
                    'name' => trim(($from['first_name'] ?? '').' '.($from['last_name'] ?? '')) ?: 'Telegram '.$from['id'],
                    'email' => "telegram-{$from['id']}@users.invalid",
                    'password' => Str::random(40), // never used: login is via Telegram allowlist only
                ]);
                $this->accounts->seedDefaults($user);
                $tu = TelegramUser::create(['user_id' => $user->id, 'telegram_id' => $from['id'], 'chat_id' => $chatId]);
            }
            $tu->fill(['chat_id' => $chatId, 'username' => $from['username'] ?? null])->save();

            return $tu->load('user');
        });
    }

    private function saveState(TelegramUser $tu, ?array $state): void
    {
        $tu->state = $state;
        $tu->save();
    }

    private function reply(string $html, array $extra = []): void
    {
        $this->telegram->sendMessage($this->chatId, $html, $extra);
    }
}
