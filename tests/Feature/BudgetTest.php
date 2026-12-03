<?php

namespace Tests\Feature;

use App\Models\BudgetNotification;
use App\Models\Category;
use App\Models\MonthlyBudget;
use App\Models\User;
use App\Services\BudgetService;
use App\Services\Telegram\TelegramClient;
use App\Services\TransactionService;
use App\Telegram\Bot;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class BudgetTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private BudgetService $budgets;

    private int $accountId;

    protected function setUp(): void
    {
        parent::setUp();
        (new CategorySeeder)->run();
        $this->user = User::factory()->create();
        $this->accountId = $this->user->accounts()->create(['name' => 'BCA'])->id;
        $this->budgets = app(BudgetService::class);
    }

    private function cat(string $type, string $name): int
    {
        return Category::where(['type' => $type, 'name' => $name])->sole()->id;
    }

    private function spend(int $amount, string $date, string $category = 'Makanan', string $type = 'expense'): void
    {
        app(TransactionService::class)->create($this->user, [
            'type' => $type, 'category_id' => $this->cat($type, $category), 'account_id' => $this->accountId,
            'amount' => $amount, 'transaction_date' => $date,
        ]);
    }

    // --- service ---

    public function test_set_and_update_overall_budget(): void
    {
        $this->budgets->set($this->user, '2026-12', 5000000);
        $this->budgets->set($this->user, '2026-12', '6000000');

        $b = MonthlyBudget::sole();
        $this->assertSame(6000000, $b->amount);
        $this->assertNull($b->category_id);
        $this->assertSame('2026-12-01', $b->month->toDateString());
    }

    public function test_category_budget_must_be_an_expense_category(): void
    {
        $this->expectException(ValidationException::class);
        $this->budgets->set($this->user, '2026-12', 1000000, $this->cat('income', 'Gaji'));
    }

    public function test_invalid_amount_or_month(): void
    {
        foreach ([[0, '2026-12'], [-5, '2026-12'], ['1.5', '2026-12'], [1000, '2026-13']] as [$amount, $month]) {
            try {
                $this->budgets->set($this->user, $month, $amount);
                $this->fail("Accepted {$amount} / {$month}");
            } catch (ValidationException) {
            }
        }
        $this->assertSame(0, MonthlyBudget::count());
    }

    public function test_status_counts_only_expenses_of_that_month_and_category(): void
    {
        $this->budgets->set($this->user, '2026-12', 1000000);
        $this->budgets->set($this->user, '2026-12', 200000, $this->cat('expense', 'Makanan'));

        $this->spend(150000, '2026-12-01');                              // counts for both
        $this->spend(100000, '2026-12-31', 'Transportasi');              // total only
        $this->spend(999999, '2026-11-30');                              // previous month
        $this->spend(5000000, '2026-12-05', 'Gaji', 'income');           // income never counts

        $status = $this->budgets->status($this->user, '2026-12')->keyBy('label');

        $this->assertSame(250000, $status['Total']['spent']);
        $this->assertSame(750000, $status['Total']['remaining']);
        $this->assertSame(25, $status['Total']['percent']);
        $this->assertSame(150000, $status['Makanan']['spent']);
        $this->assertSame(50000, $status['Makanan']['remaining']);
        $this->assertSame(75, $status['Makanan']['percent']);
        $this->assertSame(['Total', 'Makanan'], $this->budgets->status($this->user, '2026-12')->pluck('label')->all());
    }

    public function test_remove(): void
    {
        $this->budgets->set($this->user, '2026-12', 1000000, $this->cat('expense', 'Makanan'));

        $this->assertFalse($this->budgets->remove($this->user, '2026-12'));
        $this->assertTrue($this->budgets->remove($this->user, '2026-12', $this->cat('expense', 'Makanan')));
        $this->assertSame(0, MonthlyBudget::count());
    }

    public function test_notifications_fire_once_per_threshold(): void
    {
        $this->budgets->set($this->user, '2026-12', 100000);

        $this->spend(79999, '2026-12-01');
        $this->assertSame([], $this->budgets->newNotifications($this->user, ['2026-12']));

        $this->spend(1, '2026-12-02'); // exactly 80%
        $msgs = $this->budgets->newNotifications($this->user, ['2026-12']);
        $this->assertCount(1, $msgs);
        $this->assertStringContainsString('sudah 80%', $msgs[0]);
        $this->assertSame([], $this->budgets->newNotifications($this->user, ['2026-12']), 'not repeated');

        $this->spend(30000, '2026-12-03'); // 110%
        $msgs = $this->budgets->newNotifications($this->user, ['2026-12']);
        $this->assertCount(1, $msgs);
        $this->assertStringContainsString('terlampaui', $msgs[0]);
        $this->assertStringContainsString('lebih Rp 10.000', $msgs[0]);
        $this->assertSame(2, BudgetNotification::count());
    }

    public function test_jumping_past_both_thresholds_sends_one_message(): void
    {
        $this->budgets->set($this->user, '2026-12', 100000);
        $this->spend(150000, '2026-12-01');

        $msgs = $this->budgets->newNotifications($this->user, ['2026-12']);

        $this->assertCount(1, $msgs);
        $this->assertStringContainsString('terlampaui', $msgs[0]);
        $this->assertSame(2, BudgetNotification::count());
    }

    public function test_changing_the_amount_rearms_notifications(): void
    {
        $this->budgets->set($this->user, '2026-12', 100000);
        $this->spend(90000, '2026-12-01');
        $this->budgets->newNotifications($this->user, ['2026-12']);

        $this->budgets->set($this->user, '2026-12', 200000); // now 45%
        $this->assertSame(0, BudgetNotification::count());

        $this->spend(80000, '2026-12-02'); // 85%
        $this->assertCount(1, $this->budgets->newNotifications($this->user, ['2026-12']));
    }

    // --- bot ---

    private int $updateId = 0;

    private function botSetUp(): void
    {
        config(['services.telegram.token' => 'T', 'services.telegram.allowed_ids' => [7]]);
        $this->app->forgetInstance(TelegramClient::class);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        Carbon::setTestNow(Carbon::parse('2026-12-03 12:00', 'Asia/Jakarta'));
    }

    private function send(string $text): void
    {
        app(Bot::class)->handle(['update_id' => ++$this->updateId, 'message' => [
            'from' => ['id' => 7, 'first_name' => 'R'], 'chat' => ['id' => 7, 'type' => 'private'], 'text' => $text,
        ]]);
    }

    private function tapOk(): void
    {
        $ok = collect(Http::recorded())->map(fn ($p) => $p[0])
            ->filter(fn (Request $r) => str_ends_with($r->url(), '/sendMessage'))
            ->flatMap(fn (Request $r) => collect($r['reply_markup']['inline_keyboard'] ?? [])->flatten(1)->pluck('callback_data'))
            ->filter(fn ($d) => str_starts_with($d, 'ok:'))->last();

        app(Bot::class)->handle(['update_id' => ++$this->updateId, 'callback_query' => [
            'id' => 'x', 'from' => ['id' => 7], 'data' => $ok, 'message' => ['chat' => ['id' => 7, 'type' => 'private']],
        ]]);
    }

    public function test_alert_is_recorded_only_after_delivery(): void
    {
        $this->budgets->set($this->user, '2026-12', 100000);
        $this->spend(90000, '2026-12-01');

        $pending = $this->budgets->pendingNotifications($this->user, ['2026-12']);
        $this->assertCount(1, $pending);
        $this->assertSame(0, BudgetNotification::count(), 'a failed send leaves the alert pending');
        $this->assertCount(1, $this->budgets->pendingNotifications($this->user, ['2026-12']));

        ($pending[0]['record'])();
        $this->assertSame([], $this->budgets->pendingNotifications($this->user, ['2026-12']));
    }

    /** @return list<string> */
    private function replies(): array
    {
        return collect(Http::recorded())->map(fn ($p) => $p[0])
            ->filter(fn (Request $r) => str_ends_with($r->url(), '/sendMessage'))
            ->map(fn (Request $r) => $r['text'])->values()->all();
    }

    public function test_budget_commands(): void
    {
        $this->botSetUp();

        $this->send('/budget');
        $this->assertStringContainsString('Belum ada budget untuk Desember 2026', last($this->replies()));

        $this->send('/budget 5jt');
        $this->send('/budget makanan 1,5jt');
        $this->send('/budget 2027-01 kebutuhan rumah 300rb');

        $this->assertSame(5000000, MonthlyBudget::whereNull('category_id')->sole()->amount);
        $this->assertSame(1500000, MonthlyBudget::where('category_id', $this->cat('expense', 'Makanan'))->sole()->amount);
        $this->assertSame('2027-01-01', MonthlyBudget::where('category_id', $this->cat('expense', 'Kebutuhan Rumah'))->sole()->month->toDateString());

        $this->send('/budget');
        $this->assertStringContainsString('Rp 0 / Rp 1.500.000 · sisa Rp 1.500.000', last($this->replies()));

        $this->send('/budget gaji 1jt');
        $this->assertStringContainsString('tidak dikenal', last($this->replies()));

        $this->send('/budget hapus makanan');
        $this->assertStringContainsString('dihapus', last($this->replies()));
        $this->assertSame(2, MonthlyBudget::count());
    }

    public function test_alert_is_sent_after_saving_a_transaction(): void
    {
        $this->botSetUp();
        $this->send('/budget makanan 100rb');

        $this->send('pengeluaran 85000 makan siang bca');
        $this->tapOk();

        $replies = $this->replies();
        $this->assertStringContainsString('Tersimpan', $replies[count($replies) - 2]);
        $this->assertStringContainsString('Budget Makanan sudah 85%', last($replies));

        $this->send('pengeluaran 5000 kopi bca');
        $this->tapOk();
        $this->assertStringContainsString('Tersimpan', last($this->replies()), 'no repeated alert');
    }
}
