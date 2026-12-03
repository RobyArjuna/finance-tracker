<?php

namespace App\Services;

use App\Enums\TransactionType;
use App\Models\BudgetNotification;
use App\Models\MonthlyBudget;
use App\Models\User;
use App\Reports\ReportFormatter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Monthly expense budgets: overall (category null) or per expense category. */
class BudgetService
{
    /** Percent of budget at which a notification is sent, once per budget. */
    public const THRESHOLDS = [80, 100];

    public function __construct(private readonly TransactionService $transactions) {}

    /** Create or change a budget. Changing the amount re-arms its notifications. */
    public function set(User $user, string $month, int|string $amount, ?int $categoryId = null): MonthlyBudget
    {
        $data = Validator::make(
            ['month' => $month, 'amount' => $amount, 'category_id' => $categoryId],
            [
                'month' => ['required', 'date_format:Y-m'],
                'amount' => ['required', 'integer', 'min:1', 'max:'.TransactionService::MAX_AMOUNT],
                'category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')
                    ->where('type', TransactionType::Expense->value)->where('is_active', true)],
            ],
            ['category_id.exists' => 'Budget hanya untuk kategori pengeluaran yang aktif.'],
        )->validate();

        return DB::transaction(function () use ($user, $data) {
            $budget = MonthlyBudget::updateOrCreate(
                ['user_id' => $user->id, 'month' => $this->firstDay($data['month']), 'category_id' => $data['category_id']],
                ['amount' => (int) $data['amount']],
            );
            if ($budget->wasChanged('amount')) {
                $budget->notifications()->delete();
            }

            return $budget;
        });
    }

    public function remove(User $user, string $month, ?int $categoryId = null): bool
    {
        return MonthlyBudget::where(['user_id' => $user->id, 'month' => $this->firstDay($month), 'category_id' => $categoryId])
            ->delete() > 0;
    }

    /**
     * @return Collection<int, array{budget: MonthlyBudget, label: string, spent: int, remaining: int, percent: int}>
     *         overall budget first, then categories by name
     */
    public function status(User $user, string $month): Collection
    {
        return MonthlyBudget::with('category')
            ->where(['user_id' => $user->id, 'month' => $this->firstDay($month)])
            ->get()
            ->sortBy(fn (MonthlyBudget $b) => $b->category_id === null ? '' : $b->category->name)
            ->values()
            ->map(function (MonthlyBudget $b) use ($user, $month) {
                $spent = $this->spent($user, $month, $b->category_id);

                return [
                    'budget' => $b,
                    'label' => $b->category?->name ?? 'Total',
                    'spent' => $spent,
                    'remaining' => $b->amount - $spent,
                    'percent' => intdiv($spent * 100, $b->amount),
                ];
            });
    }

    public function spent(User $user, string $month, ?int $categoryId = null): int
    {
        return (int) $this->transactions
            ->query($user, ['month' => $month, 'type' => TransactionType::Expense->value, 'category_id' => $categoryId])
            ->reorder()
            ->sum('amount');
    }

    /**
     * Record and return notifications for budgets that crossed a threshold in the given months.
     * Each (budget, threshold) is notified at most once (unique index), until the budget amount changes.
     *
     * @param  list<string>  $months  Y-m
     * @return list<string> Telegram HTML messages
     */
    public function newNotifications(User $user, array $months): array
    {
        return array_map(function (array $n) {
            ($n['record'])();

            return $n['text'];
        }, $this->pendingNotifications($user, $months));
    }

    /**
     * Notifications not sent yet. Call 'record' after the message was delivered.
     *
     * @param  list<string>  $months  Y-m
     * @return list<array{text: string, record: callable}>
     */
    public function pendingNotifications(User $user, array $months): array
    {
        $pending = [];

        foreach (array_unique($months) as $month) {
            foreach ($this->status($user, $month) as $s) {
                $budget = $s['budget'];
                $reached = array_filter(self::THRESHOLDS, fn (int $t) => $s['spent'] * 100 >= $budget->amount * $t);
                $sent = $budget->notifications()->pluck('threshold')->all();
                $new = array_diff($reached, $sent);
                if ($new === []) {
                    continue;
                }

                // One message for the highest new threshold; recording marks every reached threshold as sent.
                $pending[] = [
                    'text' => $this->notificationText($s, max($new), $month),
                    'record' => function () use ($budget, $new) {
                        foreach ($new as $t) {
                            BudgetNotification::createOrFirst(['monthly_budget_id' => $budget->id, 'threshold' => $t], ['sent_at' => now()]);
                        }
                    },
                ];
            }
        }

        return $pending;
    }

    private function notificationText(array $s, int $threshold, string $month): string
    {
        $monthLabel = ucfirst(CarbonImmutable::createFromFormat('!Y-m', $month)->locale('id')->translatedFormat('F Y'));
        $head = $threshold >= 100
            ? '🚨 <b>Budget '.e($s['label']).' terlampaui</b>'
            : "⚠️ <b>Budget ".e($s['label'])." sudah {$s['percent']}%</b>";

        return $head." ({$monthLabel})\n"
            .'Terpakai '.ReportFormatter::rupiah($s['spent']).' dari '.ReportFormatter::rupiah($s['budget']->amount)
            .($s['remaining'] >= 0
                ? ', sisa '.ReportFormatter::rupiah($s['remaining']).'.'
                : ', lebih '.ReportFormatter::rupiah(-$s['remaining']).'.');
    }

    private function firstDay(string $month): string
    {
        return CarbonImmutable::createFromFormat('!Y-m', $month)->toDateString();
    }
}
