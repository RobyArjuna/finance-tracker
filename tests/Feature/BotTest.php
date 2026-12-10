<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\TelegramUser;
use App\Models\Transaction;
use App\Services\Telegram\TelegramClient;
use App\Telegram\Bot;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BotTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 1001;

    private int $updateId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        (new CategorySeeder)->run();
        config(['services.telegram.token' => 'TEST-TOKEN', 'services.telegram.allowed_ids' => [self::OWNER]]);
        $this->app->forgetInstance(TelegramClient::class);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        Carbon::setTestNow(Carbon::parse('2026-12-03 12:00', 'Asia/Jakarta'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function send(string $text, int $from = self::OWNER): void
    {
        app(Bot::class)->handle([
            'update_id' => ++$this->updateId,
            'message' => ['message_id' => $this->updateId, 'from' => ['id' => $from, 'first_name' => 'Roby'], 'chat' => ['id' => $from, 'type' => 'private'], 'text' => $text],
        ]);
    }

    /** 'ok' taps the most recent "Simpan" button (with its nonce). */
    private function tap(string $data, int $from = self::OWNER): void
    {
        if ($data === 'ok') {
            $data = $this->latestOkButton() ?? 'ok:none';
        }

        app(Bot::class)->handle([
            'update_id' => ++$this->updateId,
            'callback_query' => ['id' => 'cb'.$this->updateId, 'from' => ['id' => $from], 'data' => $data, 'message' => ['message_id' => 500, 'chat' => ['id' => $from, 'type' => 'private']]],
        ]);
    }

    /** Text of the last editMessageText call. */
    private function lastEdit(): string
    {
        return (string) collect(Http::recorded())->map(fn ($p) => $p[0])
            ->filter(fn (Request $r) => str_ends_with($r->url(), '/editMessageText'))
            ->map(fn (Request $r) => $r['text'])->last();
    }

    private function latestOkButton(): ?string
    {
        return collect(Http::recorded())->map(fn ($p) => $p[0])
            ->filter(fn (Request $r) => str_ends_with($r->url(), '/sendMessage'))
            ->flatMap(fn (Request $r) => collect($r['reply_markup']['inline_keyboard'] ?? [])->flatten(1)->pluck('callback_data'))
            ->filter(fn ($d) => str_starts_with($d, 'ok:'))
            ->last();
    }

    /** Text of the last sendMessage call. */
    private function lastReply(): string
    {
        $texts = collect(Http::recorded())
            ->map(fn ($pair) => $pair[0])
            ->filter(fn (Request $r) => str_ends_with($r->url(), '/sendMessage'))
            ->map(fn (Request $r) => $r['text']);

        return (string) $texts->last();
    }

    private function lastKeyboard(): array
    {
        $req = collect(Http::recorded())->map(fn ($p) => $p[0])
            ->filter(fn (Request $r) => str_ends_with($r->url(), '/sendMessage'))->last();

        return collect($req['reply_markup']['inline_keyboard'] ?? [])->flatten(1)->pluck('callback_data')->all();
    }

    private function catId(string $type, string $name): int
    {
        return Category::where(['type' => $type, 'name' => $name])->sole()->id;
    }

    // --- authorization ---

    public function test_unknown_users_are_rejected_and_nothing_is_stored(): void
    {
        $this->send('Pengeluaran 25000 makan siang', from: 666);
        $this->tap('ok', from: 666);

        $this->assertStringContainsString('Akses ditolak', $this->lastReply());
        $this->assertStringContainsString('666', $this->lastReply());
        $this->assertSame(0, TelegramUser::count());
        $this->assertSame(0, Transaction::count());
    }

    public function test_public_demo_lets_anyone_in_and_warns_on_start(): void
    {
        config(['services.telegram.public_demo' => true]);

        $this->send('/start', from: 777);

        $this->assertStringContainsString('Mode demo', $this->lastReply());
        $this->assertSame(1, TelegramUser::count());
    }

    public function test_demo_reset_refuses_without_demo_flag_and_demo_database(): void
    {
        $this->send('/start');

        $this->artisan('demo:reset')->assertExitCode(1); // flag off
        config(['services.telegram.public_demo' => true]);
        $this->artisan('demo:reset')->assertExitCode(1); // database is finance_test, not *_demo

        $this->assertSame(1, TelegramUser::count());
    }

    public function test_demo_reset_wipes_user_data_but_keeps_categories(): void
    {
        $this->send('Pengeluaran 25000 makan siang dari bca');
        $this->tap('ok');
        $this->assertSame(1, Transaction::count());
        $categories = Category::count();

        config(['services.telegram.public_demo' => true]);
        DB::connection()->setDatabaseName('finance_demo'); // only the name the guard reads; still the test DB
        $this->artisan('demo:reset')->assertExitCode(0);

        $this->assertSame(0, Transaction::count());
        $this->assertSame(0, TelegramUser::count());
        $this->assertSame($categories, Category::count());
    }

    public function test_denial_reply_is_rate_limited(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->send('halo', from: 666);
        }

        $sent = collect(Http::recorded())->filter(fn ($p) => str_ends_with($p[0]->url(), '/sendMessage'))->count();
        $this->assertSame(1, $sent);
    }

    public function test_group_chats_are_ignored(): void
    {
        app(Bot::class)->handle(['update_id' => 1, 'message' => [
            'from' => ['id' => self::OWNER], 'chat' => ['id' => -100123, 'type' => 'group'], 'text' => '/balance',
        ]]);

        Http::assertNothingSent();
        $this->assertSame(0, TelegramUser::count());
    }

    public function test_stale_confirm_button_does_not_act_on_a_newer_draft(): void
    {
        $this->send('pengeluaran 20000 makan bca');
        $this->tap('ok');
        $id = Transaction::sole()->id;

        $this->send("/ubah {$id} 30000");
        $staleEdit = $this->latestOkButton();
        $this->send("/hapus {$id}");

        $this->tap($staleEdit);

        $this->assertStringContainsString('kedaluwarsa', $this->lastReply());
        $this->assertSame(20000, Transaction::sole()->amount);
    }

    public function test_rate_limit(): void
    {
        for ($i = 0; $i < Bot::RATE_LIMIT_PER_MINUTE + 5; $i++) {
            $this->send('/help');
        }

        $sent = collect(Http::recorded())->filter(fn ($p) => str_ends_with($p[0]->url(), '/sendMessage'))->count();
        $this->assertSame(Bot::RATE_LIMIT_PER_MINUTE, $sent);
    }

    // --- natural-language transactions ---

    public function test_full_message_asks_for_confirmation_then_saves(): void
    {
        $this->send('Pengeluaran 25000 makan siang kategori makanan dari bca');

        $this->assertStringContainsString('Simpan transaksi ini?', $this->lastReply());
        $this->assertStringContainsString('Rp 25.000', $this->lastReply());
        $this->assertMatchesRegularExpression('/^ok:\w{12}$/', $this->lastKeyboard()[0]);
        $this->assertSame('cancel', $this->lastKeyboard()[1]);
        $this->assertSame(0, Transaction::count(), 'nothing is saved before confirmation');

        $this->tap('ok');

        $tx = Transaction::sole();
        $this->assertSame(25000, $tx->amount);
        $this->assertSame('makan siang', $tx->description);
        $this->assertSame('2026-12-03', $tx->transaction_date->toDateString());
        $this->assertSame('telegram', $tx->source);
        $this->assertStringContainsString('Tersimpan', $this->lastReply());
        $this->assertStringContainsString('WEEK 01', $this->lastReply());
        $this->assertNull(TelegramUser::sole()->state);
    }

    public function test_double_tap_on_save_stores_once(): void
    {
        $this->send('Pemasukan 6500000 gaji ke mandiri');
        $this->tap('ok');
        $this->tap('ok');

        $this->assertSame(1, Transaction::count());
        $this->assertSame(6500000, Transaction::sole()->amount);
    }

    public function test_cancel(): void
    {
        $this->send('Pengeluaran 50000 bensin transportasi bca');
        $this->tap('cancel');
        $this->tap('ok');

        $this->assertSame(0, Transaction::count());
    }

    public function test_missing_amount_and_category_are_asked(): void
    {
        $this->send('pengeluaran sesuatu bca');
        $this->assertStringContainsString('Berapa nominalnya', $this->lastReply());

        $this->send('dua puluh');
        $this->assertStringContainsString('Nominal tidak valid', $this->lastReply());

        $this->send('15rb');
        $this->assertStringContainsString('Kategorinya apa', $this->lastReply());
        $this->assertContains('cat:'.$this->catId('expense', 'Belanja'), $this->lastKeyboard());
        $this->assertNotContains('cat:'.$this->catId('income', 'Gaji'), $this->lastKeyboard());

        $this->tap('cat:'.$this->catId('expense', 'Belanja'));
        $this->assertStringContainsString('Simpan transaksi ini?', $this->lastReply());

        $this->tap('ok');
        $tx = Transaction::sole();
        $this->assertSame(15000, $tx->amount);
        $this->assertSame('Belanja', $tx->category->name);
    }

    public function test_missing_type_is_asked(): void
    {
        $this->send('100000 sesuatu bca');
        $this->assertSame(['type:income', 'type:expense'], $this->lastKeyboard());

        $this->tap('type:income');
        $this->assertStringContainsString('Kategorinya apa', $this->lastReply());

        $this->send('hadiah');
        $this->tap('ok');
        $this->assertSame('Hadiah', Transaction::sole()->category->name);
    }

    public function test_tampered_category_callback_is_rejected_by_validation(): void
    {
        $this->send('pengeluaran 10000 sesuatu bca');
        $this->tap('cat:'.$this->catId('income', 'Gaji')); // not offered for expenses
        $this->tap('ok');

        $this->assertSame(0, Transaction::count());
        $this->assertStringContainsString('Gagal menyimpan', $this->lastReply());
    }

    public function test_historical_date_goes_to_its_week(): void
    {
        $this->send('pengeluaran 20000 makan tgl 29/11 bca');
        $this->tap('ok');

        $this->assertSame('WEEK 00', Transaction::sole()->weeklyPeriod->label());
    }

    // --- edit / delete ---

    public function test_edit_and_delete(): void
    {
        $this->send('pengeluaran 20000 makan bca');
        $this->tap('ok');
        $id = Transaction::sole()->id;

        $this->send("/ubah {$id} 35000 tgl 7/12");
        $this->assertStringContainsString('Simpan perubahan', $this->lastReply());
        $this->tap('ok');
        $tx = Transaction::sole();
        $this->assertSame(35000, $tx->amount);
        $this->assertSame('WEEK 02', $tx->weeklyPeriod->label());

        $this->send("/hapus {$id}");
        $this->assertStringContainsString('Hapus transaksi ini?', $this->lastReply());
        $this->tap('ok');
        $this->assertSame(0, Transaction::count());
    }

    public function test_cannot_touch_another_users_transaction(): void
    {
        config(['services.telegram.allowed_ids' => [self::OWNER, 2002]]);
        $this->send('pengeluaran 20000 makan bca');
        $this->tap('ok');
        $id = Transaction::sole()->id;

        $this->send("/hapus {$id}", from: 2002);

        $this->assertStringContainsString('tidak ditemukan', $this->lastReply());
        $this->assertSame(1, Transaction::count());
    }

    // --- accounts ---

    public function test_account_is_asked_when_missing_and_chosen_by_button(): void
    {
        $this->send('pengeluaran 20000 makan');
        $this->assertStringContainsString('rekening mana', $this->lastReply());
        $this->assertContains('acc:new', $this->lastKeyboard());

        $mandiri = \App\Models\Account::where('name', 'Mandiri')->sole();
        $this->tap('acc:'.$mandiri->id);
        $this->assertStringContainsString('Simpan transaksi ini?', $this->lastReply());
        $this->assertStringContainsString('Mandiri', $this->lastReply());

        $this->tap('ok');
        $this->assertSame($mandiri->id, Transaction::sole()->account_id);
    }

    public function test_account_can_be_typed_in_a_reply_or_created_on_the_fly(): void
    {
        $this->send('pengeluaran 20000 makan');
        $this->send('shopee');
        $this->assertStringContainsString('Simpan transaksi ini?', $this->lastReply());

        $this->send('/batal');
        $this->send('pemasukan 100000 hadiah');
        $this->tap('acc:new');
        $this->send('Dana');
        $this->assertStringContainsString('Simpan transaksi ini?', $this->lastReply());
        $this->tap('ok');

        $dana = \App\Models\Account::where('name', 'Dana')->sole();
        $this->assertSame($dana->id, Transaction::sole()->account_id);
    }

    public function test_another_users_account_button_is_ignored(): void
    {
        config(['services.telegram.allowed_ids' => [self::OWNER, 2002]]);
        $this->send('hai', from: 2002);
        $foreign = \App\Models\Account::where('user_id', TelegramUser::where('telegram_id', 2002)->sole()->user_id)->first();

        $this->send('pengeluaran 20000 makan');
        $this->tap('acc:'.$foreign->id);
        $this->tap('ok');

        $this->assertSame(0, Transaction::count());
    }

    public function test_saldo_and_rekening_commands(): void
    {
        $this->send('/rekening');
        $this->assertStringContainsString('BCA', $this->lastReply());

        $this->send('/rekening tambah Dana 50rb');
        $this->send('/rekening saldo bca 1jt');
        $this->send('pengeluaran 25000 makan bca');
        $this->tap('ok');
        $this->send('pemasukan 500000 gaji ke dana');
        $this->tap('ok');

        $this->send('/saldo');
        $this->tap('bal:show');
        $reply = $this->lastEdit();
        $this->assertStringContainsString('BCA: <b>Rp 975.000</b>', $reply);
        $this->assertStringContainsString('Dana: <b>Rp 550.000</b>', $reply);
        $this->assertStringContainsString('Total: <b>Rp 1.525.000</b>', $reply);

        $this->send('/rekening hapus bca');
        $this->assertStringContainsString('tidak bisa', mb_strtolower($this->lastReply()));
        $this->send('/rekening hapus mandiri');
        $this->assertNull(\App\Models\Account::where('name', 'Mandiri')->first());
    }

    // --- hidden balance ---

    public function test_saldo_is_masked_until_revealed_then_hidden_again(): void
    {
        $this->send('pemasukan 6500000 gaji ke bca');
        $this->tap('ok');

        $this->send('/saldo');
        $this->assertStringNotContainsString('Rp', $this->lastReply());
        $this->assertStringNotContainsString('6.500.000', $this->lastReply());
        $this->assertSame(['bal:show'], $this->lastKeyboard());

        $this->tap('bal:show');
        $this->assertStringContainsString('BCA: <b>Rp 6.500.000</b>', $this->lastEdit());
        $this->assertSame(1, \DB::table('balance_reveals')->count());
        $this->assertSame(Bot::BALANCE_REVEAL_SECONDS, app(Bot::class)->secondsUntilNextHide());

        $this->assertSame(0, app(Bot::class)->hideExpiredBalances(), 'not due yet');

        Carbon::setTestNow(Carbon::now()->addSeconds(Bot::BALANCE_REVEAL_SECONDS + 1));
        $this->assertSame(1, app(Bot::class)->hideExpiredBalances());
        $this->assertStringNotContainsString('6.500.000', $this->lastEdit());
        $this->assertSame(0, \DB::table('balance_reveals')->count());
        $this->assertNull(app(Bot::class)->secondsUntilNextHide());
    }

    public function test_hide_button_masks_immediately(): void
    {
        $this->send('/saldo');
        $this->tap('bal:show');
        $this->tap('bal:hide');

        $this->assertStringContainsString('Disembunyikan', $this->lastEdit());
        $this->assertSame(0, \DB::table('balance_reveals')->count());
    }

    public function test_balance_buttons_are_ignored_for_unknown_users(): void
    {
        $this->tap('bal:show', from: 666);

        $this->assertSame(0, \DB::table('balance_reveals')->count());
        $this->assertSame('', $this->lastEdit());
    }

    public function test_failure_to_edit_an_expired_message_still_clears_it(): void
    {
        $this->send('/saldo');
        $this->tap('bal:show');
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'message to edit not found'], 400)]);

        Carbon::setTestNow(Carbon::now()->addSeconds(Bot::BALANCE_REVEAL_SECONDS + 1));
        app(Bot::class)->hideExpiredBalances();

        $this->assertSame(0, \DB::table('balance_reveals')->count());
    }

    // --- export ---

    private function lastDocument(): ?array
    {
        $req = collect(Http::recorded())->map(fn ($p) => $p[0])
            ->filter(fn (Request $r) => str_ends_with($r->url(), '/sendDocument'))->last();

        return $req ? collect($req->data())->firstWhere('name', 'document') : null;
    }

    public function test_export_sends_a_csv_with_safe_cells(): void
    {
        $this->send('pengeluaran 25000 =cmd|calc bca');
        $this->tap('cat:'.$this->catId('expense', 'Makanan'));
        $this->tap('ok');
        $this->send('pemasukan 6500000 gaji ke mandiri tgl 29/11');
        $this->tap('ok');

        $this->send('/export all');
        $doc = $this->lastDocument();
        $this->assertSame('transaksi-semua.csv', $doc['filename']);
        $lines = explode("\n", trim(substr($doc['contents'], 3)));
        $this->assertSame('id,tanggal,periode,jenis,kategori,rekening,jumlah,keterangan', $lines[0]);
        $this->assertStringContainsString(',"WEEK 00",income,Gaji,Mandiri,6500000,', $lines[1]);
        $this->assertStringContainsString("'=cmd|calc", $lines[2]);

        $this->send('/export 2026-12');
        $this->assertSame('transaksi-2026-12.csv', $this->lastDocument()['filename']);
        $this->assertStringNotContainsString('Gaji', $this->lastDocument()['contents']);
    }

    public function test_export_validates_and_handles_empty(): void
    {
        $this->send('/export besok');
        $this->assertStringContainsString('Pakai:', $this->lastReply());

        $this->send('/export');
        $this->assertStringContainsString('Tidak ada transaksi', $this->lastReply());
        $this->assertNull($this->lastDocument());
    }

    // --- read-only commands and questions ---

    public function test_commands_respond(): void
    {
        $this->send('pemasukan 6500000 gaji ke bca');
        $this->tap('ok');
        $this->send('pengeluaran 25000 makan siang bca');
        $this->tap('ok');

        $this->send('/start');
        $this->assertStringContainsString('Pencatat Keuangan', $this->lastReply());

        $this->send('/today');
        $this->assertStringContainsString('Rp 25.000', $this->lastReply());
        $this->assertStringContainsString('Rp 6.500.000', $this->lastReply());

        $this->send('/week');
        $this->assertStringContainsString('WEEK 01', $this->lastReply());

        $this->send('/week 0');
        $this->assertStringContainsString('WEEK 00', $this->lastReply());

        $this->send('/month');
        $this->assertStringContainsString('Desember 2026', $this->lastReply());

        $this->send('/saldo');
        $this->tap('bal:show');
        $this->assertStringContainsString('Total: <b>Rp 6.475.000</b>', $this->lastEdit());

        $this->send('/history');
        $this->assertStringContainsString('makan siang', $this->lastReply());

        $this->send('/categories');
        $this->assertStringContainsString('Kebutuhan Rumah', $this->lastReply());

        $this->send('/report');
        $this->assertStringContainsString('WEEK 00', $this->lastReply()); // last week

        $this->send('/report 2026-12');
        $this->assertStringContainsString('Desember 2026', $this->lastReply());

        $this->send('/nope');
        $this->assertStringContainsString('Perintah tidak dikenal', $this->lastReply());
    }

    public function test_natural_language_questions(): void
    {
        $this->send('pengeluaran 25000 makan siang bca');
        $this->tap('ok');

        $this->send('Berapa pengeluaran saya minggu ini?');
        $this->assertStringContainsString('WEEK 01', $this->lastReply());
        $this->assertStringContainsString('Pengeluaran: <b>Rp 25.000</b>', $this->lastReply());

        $this->send('Berikan laporan WEEK 01');
        $this->assertStringContainsString('Laporan Mingguan — WEEK 01', $this->lastReply());
    }

    public function test_unknown_text_gets_help(): void
    {
        $this->send('halo');

        $this->assertStringContainsString('belum mengerti', $this->lastReply());
    }

    public function test_token_is_only_used_in_the_api_url(): void
    {
        $this->send('/help');

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/botTEST-TOKEN/')
            && ! str_contains(json_encode($r->data()), 'TEST-TOKEN'));
    }
}
