<?php

namespace App\Reports;

use App\Models\Transaction;
use Carbon\CarbonImmutable;

/** Totals for one date range. All amounts are whole rupiah (int). */
final readonly class PeriodSummary
{
    /**
     * @param  list<array{category: string, amount: int}>  $expenseBreakdown  sorted by amount, largest first
     */
    public function __construct(
        public string $label,
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        public int $income,
        public int $expense,
        public array $expenseBreakdown,
        public ?Transaction $largestExpense,
        public int $count,
    ) {}

    public function net(): int
    {
        return $this->income - $this->expense;
    }

    /** @return array{category: string, amount: int}|null */
    public function topExpenseCategory(): ?array
    {
        return $this->expenseBreakdown[0] ?? null;
    }
}
