<?php

namespace App\Services;

use App\Enums\TransactionType;
use App\Models\User;
use App\Reports\PeriodSummary;
use App\Reports\Report;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class ReportService
{
    public function __construct(
        private readonly TransactionService $transactions,
        private readonly WeeklyPeriodService $periods,
    ) {}

    public function weekly(User $user, int $week): Report
    {
        return new Report('weekly', $this->week($user, $week), $this->week($user, $week - 1));
    }

    /** @param  string  $month  Y-m */
    public function monthly(User $user, string $month): Report
    {
        $start = CarbonImmutable::createFromFormat('!Y-m', $month);

        return new Report('monthly', $this->month($user, $start), $this->month($user, $start->subMonthNoOverflow()));
    }

    /** Week number of "today" in the app timezone. */
    public function currentWeek(): int
    {
        return $this->periods->numberFor(CarbonImmutable::now());
    }

    private function week(User $user, int $week): PeriodSummary
    {
        $period = $this->periods->forNumber($week);

        return $this->summarize($user, $period->label(), $period->start_date, $period->end_date);
    }

    private function month(User $user, CarbonImmutable $start): PeriodSummary
    {
        $label = ucfirst($start->locale('id')->translatedFormat('F Y'));

        return $this->summarize($user, $label, $start, $start->endOfMonth()->startOfDay());
    }

    public function summarize(User $user, string $label, CarbonImmutable $from, CarbonImmutable $to): PeriodSummary
    {
        $base = fn () => $this->transactions
            ->query($user, ['date_from' => $from->toDateString(), 'date_to' => $to->toDateString()])
            ->reorder();

        $totals = $base()
            ->select('type', DB::raw('SUM(amount) AS total'), DB::raw('COUNT(*) AS n'))
            ->groupBy('type')
            ->toBase()
            ->get()
            ->keyBy('type');

        $breakdown = $base()
            ->where('transactions.type', TransactionType::Expense)
            ->join('categories', 'categories.id', '=', 'transactions.category_id')
            ->groupBy('categories.name')
            ->select('categories.name AS category', DB::raw('SUM(transactions.amount) AS amount'))
            ->orderByDesc('amount')
            ->orderBy('categories.name')
            ->toBase()
            ->get()
            ->map(fn ($row) => ['category' => $row->category, 'amount' => (int) $row->amount])
            ->all();

        $largest = $base()
            ->where('type', TransactionType::Expense)
            ->with('category')
            ->orderByDesc('amount')
            ->orderBy('transaction_date')
            ->orderBy('id')
            ->first();

        return new PeriodSummary(
            label: $label,
            from: $from,
            to: $to,
            income: (int) ($totals['income']->total ?? 0),
            expense: (int) ($totals['expense']->total ?? 0),
            expenseBreakdown: $breakdown,
            largestExpense: $largest,
            count: (int) ($totals['income']->n ?? 0) + (int) ($totals['expense']->n ?? 0),
        );
    }
}
