<?php

namespace App\Services;

use App\Models\WeeklyPeriod;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

class WeeklyPeriodService
{
    private readonly CarbonImmutable $anchor;

    public function __construct(?string $anchor = null)
    {
        $this->anchor = CarbonImmutable::parse($anchor ?? config('finance.week_anchor'))->startOfDay();

        if (! $this->anchor->isMonday()) {
            throw new InvalidArgumentException("Week anchor {$this->anchor->toDateString()} is not a Monday.");
        }
    }

    /** Week number for a calendar date: 1 for the anchor week, 0 / negative before it. */
    public function numberFor(DateTimeInterface|string $date): int
    {
        $days = (int) round($this->anchor->diffInDays($this->toDate($date), false));

        return intdiv($days - $this->mod($days, 7), 7) + 1; // floor division, also for negative days
    }

    public function startOf(int $number): CarbonImmutable
    {
        return $this->anchor->addWeeks($number - 1);
    }

    /** Find or create the period containing $date (the transaction date, never the creation time). */
    public function forDate(DateTimeInterface|string $date): WeeklyPeriod
    {
        return $this->forNumber($this->numberFor($date));
    }

    public function forNumber(int $number): WeeklyPeriod
    {
        $start = $this->startOf($number);

        return WeeklyPeriod::createOrFirst(
            ['number' => $number],
            ['start_date' => $start->toDateString(), 'end_date' => $start->addDays(6)->toDateString()],
        );
    }

    private function toDate(DateTimeInterface|string $date): CarbonImmutable
    {
        // Take only the calendar date in the app timezone; time of day must not shift the week.
        if ($date instanceof DateTimeInterface) {
            $date = CarbonImmutable::instance($date)->setTimezone(config('app.timezone'))->toDateString();
        }

        return CarbonImmutable::parse($date)->startOfDay();
    }

    private function mod(int $a, int $b): int
    {
        return (($a % $b) + $b) % $b;
    }
}
