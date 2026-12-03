<?php

namespace Tests\Feature;

use App\Enums\TransactionType;
use App\Models\Category;
use App\Models\MonthlyBudget;
use App\Models\ReportLog;
use App\Models\TelegramUser;
use App\Models\Transaction;
use App\Models\User;
use App\Models\WeeklyPeriod;
use Database\Seeders\CategorySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransactionModelTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        (new CategorySeeder)->run();
        $this->user = User::factory()->create();
    }

    private function category(string $type, string $name): Category
    {
        return Category::where(['type' => $type, 'name' => $name])->sole();
    }

    private function makeTransaction(array $overrides = []): Transaction
    {
        $category = $this->category('expense', 'Makanan');

        return Transaction::create([
            'user_id' => $this->user->id,
            'type' => TransactionType::Expense,
            'category_id' => $category->id,
            'amount' => 25000,
            'transaction_date' => '2026-12-03',
            'description' => 'makan siang',
            ...$overrides,
        ]);
    }

    public function test_seeder_creates_default_categories_idempotently(): void
    {
        (new CategorySeeder)->run();

        $this->assertSame(6, Category::ofType(TransactionType::Income)->count());
        $this->assertSame(9, Category::ofType(TransactionType::Expense)->count());
    }

    public function test_expense_is_assigned_to_the_week_of_its_date(): void
    {
        $tx = $this->makeTransaction(['transaction_date' => '2026-12-07']);

        $this->assertSame(25000, $tx->fresh()->amount);
        $this->assertSame(TransactionType::Expense, $tx->fresh()->type);
        $this->assertSame('WEEK 02', $tx->weeklyPeriod->label());
        $this->assertSame('2026-12-07', $tx->weeklyPeriod->start_date->toDateString());
        $this->assertSame('2026-12-13', $tx->weeklyPeriod->end_date->toDateString());
    }

    public function test_income_transaction_is_stored(): void
    {
        $tx = $this->makeTransaction([
            'type' => TransactionType::Income,
            'category_id' => $this->category('income', 'Gaji')->id,
            'amount' => 6500000,
        ]);

        $this->assertSame(6500000, $tx->fresh()->amount);
        $this->assertSame('Gaji', $tx->category->name);
    }

    public function test_historical_transaction_gets_its_historical_period(): void
    {
        $tx = $this->makeTransaction(['transaction_date' => '2026-11-15']); // Sunday: week 9-15 Nov

        $this->assertSame(-2, $tx->weeklyPeriod->number);
        $this->assertSame('WEEK -02', $tx->weeklyPeriod->label());
        $this->assertSame('2026-11-09', $tx->weeklyPeriod->start_date->toDateString());
        $this->assertSame('2026-11-15', $tx->weeklyPeriod->end_date->toDateString());
    }

    public function test_changing_the_date_recalculates_the_period(): void
    {
        $tx = $this->makeTransaction(['transaction_date' => '2026-12-06']); // Sunday, WEEK 01
        $this->assertSame(1, $tx->weeklyPeriod->number);

        $tx->update(['transaction_date' => '2026-12-14']); // Monday, WEEK 03

        $this->assertSame(3, $tx->fresh()->weeklyPeriod->number);
    }

    public function test_editing_other_fields_keeps_the_period(): void
    {
        $tx = $this->makeTransaction(['transaction_date' => '2026-12-01']);
        $period = $tx->weekly_period_id;

        $tx->update(['amount' => 30000]);

        $this->assertSame($period, $tx->fresh()->weekly_period_id);
        $this->assertSame(30000, $tx->fresh()->amount);
    }

    public function test_transactions_in_the_same_week_share_one_period_row(): void
    {
        $this->makeTransaction(['transaction_date' => '2026-11-30']);
        $this->makeTransaction(['transaction_date' => '2026-12-06']);

        $this->assertSame(1, WeeklyPeriod::count());
    }

    public function test_deleting_a_transaction(): void
    {
        $tx = $this->makeTransaction();
        $tx->delete();

        $this->assertDatabaseMissing('transactions', ['id' => $tx->id]);
    }

    public function test_amount_must_be_positive(): void
    {
        $this->expectException(QueryException::class);
        $this->makeTransaction(['amount' => 0]);
    }

    public function test_category_type_must_match_transaction_type(): void
    {
        $this->expectException(QueryException::class);
        $this->makeTransaction(['type' => TransactionType::Income]); // Makanan is an expense category
    }

    public function test_category_in_use_cannot_be_deleted(): void
    {
        $tx = $this->makeTransaction();

        $this->expectException(QueryException::class);
        $tx->category->delete();
    }

    public function test_only_one_overall_budget_per_month(): void
    {
        MonthlyBudget::create(['user_id' => $this->user->id, 'month' => '2026-12-01', 'amount' => 5000000]);

        $this->expectException(QueryException::class);
        MonthlyBudget::create(['user_id' => $this->user->id, 'month' => '2026-12-01', 'amount' => 6000000]);
    }

    public function test_report_log_is_unique_per_recipient_and_period(): void
    {
        $tg = TelegramUser::create(['user_id' => $this->user->id, 'telegram_id' => 111, 'chat_id' => 111]);
        $row = ['telegram_user_id' => $tg->id, 'type' => 'weekly', 'period_start' => '2026-11-30', 'period_end' => '2026-12-06'];
        ReportLog::create($row);

        $this->expectException(QueryException::class);
        ReportLog::create($row);
    }
}
