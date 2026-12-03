<?php

namespace Tests\Unit;

use App\Services\WeeklyPeriodService;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WeeklyPeriodNumberTest extends TestCase
{
    public static function dates(): array
    {
        return [
            'anchor monday' => ['2026-11-30', 1],
            'week 01 sunday' => ['2026-12-06', 1],
            'week 02 monday' => ['2026-12-07', 2],
            'week 02 sunday' => ['2026-12-13', 2],
            'week 03 monday' => ['2026-12-14', 3],
            'week 03 sunday' => ['2026-12-20', 3],
            'week 04 monday' => ['2026-12-21', 4],
            'week 04 sunday' => ['2026-12-27', 4],
            'across new year' => ['2027-01-01', 5],
            'one year later' => ['2027-11-29', 53],
            'sunday before anchor' => ['2026-11-29', 0],
            'monday before anchor' => ['2026-11-23', 0],
            'two weeks before' => ['2026-11-22', -1],
            'historical' => ['2026-01-01', -47],
        ];
    }

    #[DataProvider('dates')]
    public function test_number_follows_the_calendar_date(string $date, int $expected): void
    {
        $this->assertSame($expected, (new WeeklyPeriodService('2026-11-30'))->numberFor($date));
    }

    public function test_time_of_day_and_timezone_do_not_shift_the_week(): void
    {
        $service = new WeeklyPeriodService('2026-11-30');

        // Sunday 23:59 WIB is still WEEK 01.
        $this->assertSame(1, $service->numberFor(CarbonImmutable::parse('2026-12-06 23:59:59', 'Asia/Jakarta')));
        // Sunday 20:00 UTC = Monday 03:00 WIB: WEEK 02.
        $this->assertSame(2, $service->numberFor(CarbonImmutable::parse('2026-12-06 20:00:00', 'UTC')));
    }

    public function test_start_of_week_is_always_monday(): void
    {
        $service = new WeeklyPeriodService('2026-11-30');

        $this->assertSame('2026-12-21', $service->startOf(4)->toDateString());
        $this->assertSame('2026-11-23', $service->startOf(0)->toDateString());
        $this->assertTrue($service->startOf(-10)->isMonday());
    }

    public function test_anchor_must_be_a_monday(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new WeeklyPeriodService('2026-12-01');
    }
}
