<?php

use App\Services\ReportService;
use App\Services\WeeklyReportSender;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('report:weekly {--week= : Week number (default: the week before this one)}', function (ReportService $reports, WeeklyReportSender $sender) {
    $week = $this->option('week') !== null ? (int) $this->option('week') : $reports->currentWeek() - 1;
    $result = $sender->send($week);
    $this->info("Week {$week}: sent {$result['sent']}, skipped {$result['skipped']}, failed {$result['failed']}");
})->purpose('Send the weekly report to every registered Telegram user (once per week)');

// Monday 08:00 WIB; the following hourly runs only retry failed deliveries (sent ones are skipped).
Schedule::command('report:weekly')
    ->cron('0 8-23 * * 1')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping();
