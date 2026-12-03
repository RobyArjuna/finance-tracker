<?php

namespace Tests\Feature;

use App\Enums\TransactionType;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TransactionService;
use Database\Seeders\CategorySeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TransactionServiceTest extends TestCase
{
    use RefreshDatabase;

    private TransactionService $service;

    private User $user;

    private int $accountId;

    protected function setUp(): void
    {
        parent::setUp();
        (new CategorySeeder)->run();
        $this->service = app(TransactionService::class);
        $this->user = User::factory()->create();
        $this->accountId = $this->user->accounts()->create(['name' => 'BCA'])->id;
    }

    private function categoryId(string $type, string $name): int
    {
        return Category::where(['type' => $type, 'name' => $name])->sole()->id;
    }

    private function expense(array $overrides = []): Transaction
    {
        return $this->service->create($this->user, [
            'type' => 'expense',
            'category_id' => $this->categoryId('expense', 'Makanan'),
            'account_id' => $this->accountId,
            'amount' => 25000,
            'transaction_date' => '2026-12-03',
            'description' => 'makan siang',
            ...$overrides,
        ]);
    }

    private function income(array $overrides = []): Transaction
    {
        return $this->service->create($this->user, [
            'type' => 'income',
            'category_id' => $this->categoryId('income', 'Gaji'),
            'account_id' => $this->accountId,
            'amount' => 6500000,
            'transaction_date' => '2026-12-01',
            'description' => 'gaji',
            ...$overrides,
        ]);
    }

    // --- create ---

    public function test_create_expense(): void
    {
        $tx = $this->expense();

        $this->assertSame(TransactionType::Expense, $tx->type);
        $this->assertSame(25000, $tx->amount);
        $this->assertSame('Makanan', $tx->category->name);
        $this->assertSame('WEEK 01', $tx->weeklyPeriod->label());
        $this->assertSame('telegram', $tx->fresh()->source);
    }

    public function test_create_income(): void
    {
        $tx = $this->income();

        $this->assertSame(TransactionType::Income, $tx->type);
        $this->assertSame(6500000, $tx->fresh()->amount);
    }

    public function test_numeric_string_amount_is_stored_as_integer(): void
    {
        $this->assertSame(50000, $this->expense(['amount' => '50000'])->fresh()->amount);
    }

    public static function invalidInput(): array
    {
        return [
            'zero amount' => [['amount' => 0], 'amount'],
            'negative amount' => [['amount' => -1000], 'amount'],
            'fractional amount' => [['amount' => '25000.50'], 'amount'],
            'amount over limit' => [['amount' => TransactionService::MAX_AMOUNT + 1], 'amount'],
            'text amount' => [['amount' => 'dua puluh ribu'], 'amount'],
            'unknown type' => [['type' => 'transfer'], 'type'],
            'missing category' => [['category_id' => null], 'category_id'],
            'unknown category' => [['category_id' => 999999], 'category_id'],
            'bad date' => [['transaction_date' => '03-12-2026'], 'transaction_date'],
            'impossible date' => [['transaction_date' => '2026-02-30'], 'transaction_date'],
            'long description' => [['description' => str_repeat('x', 256)], 'description'],
        ];
    }

    #[DataProvider('invalidInput')]
    public function test_invalid_input_is_rejected(array $override, string $field): void
    {
        try {
            $this->expense($override);
            $this->fail('Expected validation to fail');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }
        $this->assertSame(0, Transaction::count());
    }

    public function test_account_is_required_and_must_be_the_users_own(): void
    {
        $other = User::factory()->create()->accounts()->create(['name' => 'BCA']);

        foreach ([null, 999999, $other->id] as $bad) {
            try {
                $this->expense(['account_id' => $bad]);
                $this->fail('Accepted account '.json_encode($bad));
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('account_id', $e->errors());
            }
        }
        $this->assertSame(0, Transaction::count());
    }

    public function test_update_can_move_a_transaction_to_another_account(): void
    {
        $mandiri = $this->user->accounts()->create(['name' => 'Mandiri']);
        $tx = $this->expense();

        $this->service->update($this->user, $tx, ['account_id' => $mandiri->id]);

        $this->assertSame($mandiri->id, $tx->fresh()->account_id);
    }

    public function test_legacy_transaction_without_account_needs_one_on_edit(): void
    {
        $tx = $this->expense();
        $tx->forceFill(['account_id' => null])->saveQuietly();

        try {
            $this->service->update($this->user, $tx->fresh(), ['amount' => 1000]);
            $this->fail('Expected validation to fail');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('account_id', $e->errors());
        }

        $this->service->update($this->user, $tx->fresh(), ['amount' => 1000, 'account_id' => $this->accountId]);
        $this->assertSame($this->accountId, $tx->fresh()->account_id);
    }

    public function test_category_must_match_the_transaction_type(): void
    {
        $this->expectException(ValidationException::class);
        $this->expense(['category_id' => $this->categoryId('income', 'Gaji')]);
    }

    public function test_inactive_category_is_rejected(): void
    {
        Category::whereKey($this->categoryId('expense', 'Hiburan'))->update(['is_active' => false]);

        $this->expectException(ValidationException::class);
        $this->expense(['category_id' => $this->categoryId('expense', 'Hiburan')]);
    }

    // --- update / delete ---

    public function test_update_amount_and_description(): void
    {
        $tx = $this->expense();

        $updated = $this->service->update($this->user, $tx, ['amount' => 30000, 'description' => 'makan malam']);

        $this->assertSame(30000, $updated->fresh()->amount);
        $this->assertSame('makan malam', $updated->fresh()->description);
    }

    public function test_update_date_moves_the_transaction_to_its_new_week(): void
    {
        $tx = $this->expense(['transaction_date' => '2026-12-06']);

        $updated = $this->service->update($this->user, $tx, ['transaction_date' => '2026-12-07']);

        $this->assertSame('WEEK 02', $updated->weeklyPeriod->label());
    }

    public function test_update_type_without_matching_category_is_rejected(): void
    {
        $tx = $this->expense();

        try {
            $this->service->update($this->user, $tx, ['type' => 'income']);
            $this->fail('Expected validation to fail');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('category_id', $e->errors());
        }
        $this->assertSame(TransactionType::Expense, $tx->fresh()->type);
    }

    public function test_update_type_with_matching_category(): void
    {
        $tx = $this->expense();

        $updated = $this->service->update($this->user, $tx, [
            'type' => 'income',
            'category_id' => $this->categoryId('income', 'Hadiah'),
        ]);

        $this->assertSame(TransactionType::Income, $updated->fresh()->type);
    }

    public function test_invalid_update_keeps_the_original(): void
    {
        $tx = $this->expense();

        try {
            $this->service->update($this->user, $tx, ['amount' => -5]);
        } catch (ValidationException) {
        }

        $this->assertSame(25000, $tx->fresh()->amount);
    }

    public function test_delete(): void
    {
        $tx = $this->expense();
        $this->service->delete($this->user, $tx);

        $this->assertNull(Transaction::find($tx->id));
    }

    public function test_other_users_cannot_read_update_or_delete(): void
    {
        $tx = $this->expense();
        $other = User::factory()->create();

        try {
            $this->service->find($other, $tx->id);
            $this->fail('Expected not found');
        } catch (ModelNotFoundException) {
        }

        try {
            $this->service->update($other, $tx, ['amount' => 1]);
            $this->fail('Expected authorization failure');
        } catch (AuthorizationException) {
        }

        $this->expectException(AuthorizationException::class);
        try {
            $this->service->delete($other, $tx);
        } finally {
            $this->assertSame(25000, $tx->fresh()->amount);
        }
    }

    public function test_find_returns_details(): void
    {
        $tx = $this->expense();
        $found = $this->service->find($this->user, $tx->id);

        $this->assertTrue($found->relationLoaded('category'));
        $this->assertSame('makan siang', $found->description);
    }

    // --- filters, search, pagination ---

    private function seedHistory(): void
    {
        $this->expense(['transaction_date' => '2026-11-29', 'amount' => 10000, 'description' => 'nasi goreng']); // WEEK 00
        $this->expense(['transaction_date' => '2026-11-30', 'amount' => 20000, 'description' => 'bakso']);       // WEEK 01
        $this->expense([
            'transaction_date' => '2026-12-06', 'amount' => 50000, 'description' => 'bensin',
            'category_id' => $this->categoryId('expense', 'Transportasi'),
        ]); // WEEK 01
        $this->income(['transaction_date' => '2026-12-07']);                                                     // WEEK 02
        $this->expense(['transaction_date' => '2026-12-31', 'amount' => 30000, 'description' => 'tahun baru']);  // WEEK 05
        $this->expense(['transaction_date' => '2027-01-01', 'amount' => 40000, 'description' => 'sarapan']);     // WEEK 05
    }

    private function amounts(array $filters): array
    {
        return $this->service->query($this->user, $filters)->pluck('amount')->all();
    }

    public function test_results_are_newest_first(): void
    {
        $this->seedHistory();

        $this->assertSame([40000, 30000, 6500000, 50000, 20000, 10000], $this->amounts([]));
    }

    public function test_filter_by_type(): void
    {
        $this->seedHistory();

        $this->assertSame([6500000], $this->amounts(['type' => 'income']));
        $this->assertCount(5, $this->amounts(['type' => 'expense']));
    }

    public function test_filter_by_category(): void
    {
        $this->seedHistory();

        $this->assertSame([50000], $this->amounts(['category_id' => $this->categoryId('expense', 'Transportasi')]));
    }

    public function test_filter_by_date_range_is_inclusive(): void
    {
        $this->seedHistory();

        $this->assertSame([6500000, 50000, 20000], $this->amounts(['date_from' => '2026-11-30', 'date_to' => '2026-12-07']));
    }

    public function test_filter_by_week_uses_monday_to_sunday(): void
    {
        $this->seedHistory();

        $this->assertSame([50000, 20000], $this->amounts(['week' => 1]));
        $this->assertSame([10000], $this->amounts(['week' => 0]));
        $this->assertSame([40000, 30000], $this->amounts(['week' => 5]));
    }

    public function test_filter_by_month_respects_month_boundaries(): void
    {
        $this->seedHistory();

        // WEEK 01 spans 30 Nov - 6 Dec: monthly filters split it by calendar month.
        $this->assertSame([30000, 6500000, 50000], $this->amounts(['month' => '2026-12']));
        $this->assertSame([20000, 10000], $this->amounts(['month' => '2026-11']));
        $this->assertSame([40000], $this->amounts(['month' => '2027-01']));
    }

    public function test_search_matches_description_and_category_case_insensitively(): void
    {
        $this->seedHistory();

        $this->assertSame([50000], $this->amounts(['search' => 'BENSIN']));
        $this->assertSame([50000], $this->amounts(['search' => 'transport']));
        $this->assertSame([], $this->amounts(['search' => '100%']));
    }

    public function test_filters_combine(): void
    {
        $this->seedHistory();

        $this->assertSame([20000], $this->amounts(['week' => 1, 'search' => 'bakso', 'type' => 'expense']));
    }

    public function test_invalid_filter_is_rejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->amounts(['month' => '2026-13']);
    }

    public function test_pagination(): void
    {
        $this->seedHistory();

        $page = $this->service->paginate($this->user, [], perPage: 4, page: 2);

        $this->assertSame(6, $page->total());
        $this->assertSame(2, $page->lastPage());
        $this->assertSame([20000, 10000], collect($page->items())->pluck('amount')->all());
    }

    public function test_other_users_transactions_are_never_listed(): void
    {
        $this->seedHistory();
        $other = User::factory()->create();

        $this->assertSame(0, $this->service->query($other)->count());
    }
}
