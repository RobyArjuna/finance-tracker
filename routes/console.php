<?php

use App\Models\Setting;
use App\Services\ReportService;
use App\Services\Telegram\TelegramClient;
use App\Services\WeeklyReportSender;
use App\Telegram\Bot;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('report:weekly {--week= : Week number (default: the week before this one)}', function (ReportService $reports, WeeklyReportSender $sender) {
    $week = $this->option('week') !== null ? (int) $this->option('week') : $reports->currentWeek() - 1;
    $result = $sender->send($week);
    $this->info("Week {$week}: sent {$result['sent']}, skipped {$result['skipped']}, failed {$result['failed']}");
})->purpose('Send the weekly report to every registered Telegram user (once per week)');

Artisan::command('telegram:poll {--timeout=25 : Long-polling timeout in seconds}', function (TelegramClient $telegram, Bot $bot) {
    if (! config('services.telegram.token')) {
        $this->error('TELEGRAM_BOT_TOKEN is not set; sleeping 5 minutes before exiting.');
        sleep(300); // avoid a fast restart loop under Docker

        return 1;
    }

    $running = true;
    $this->trap([SIGTERM, SIGINT], function () use (&$running) {
        $running = false;
    });

    $offset = (int) Setting::getValue('telegram.offset', 0);
    $this->info("Polling Telegram (offset {$offset})");

    while ($running) {
        // Re-mask revealed balances; poll briefly while one is waiting so it hides on time.
        $timeout = (int) $this->option('timeout');
        try {
            $bot->hideExpiredBalances();
            $wait = $bot->secondsUntilNextHide();
            $timeout = $wait === null ? $timeout : max(1, min($timeout, $wait));
        } catch (Throwable $e) {
            Log::warning('Hiding balances failed', ['error' => $e->getMessage()]);
        }

        try {
            $updates = $telegram->getUpdates($offset, $timeout);
        } catch (Throwable $e) {
            Log::warning('Telegram getUpdates failed', ['error' => $e->getMessage()]);
            sleep(5);

            continue;
        }

        foreach ($updates as $update) {
            // Persist the offset before handling: a crash skips one update instead of saving a transaction twice.
            $offset = $update['update_id'] + 1;
            Setting::putValue('telegram.offset', $offset);

            try {
                $bot->handle($update);
            } catch (Throwable $e) {
                Log::error('Telegram update failed', ['update_id' => $update['update_id'], 'error' => $e->getMessage()]);
            }
        }
    }

    $this->info('Stopped.');
})->purpose('Run the Telegram bot (long polling)');

Artisan::command('demo:reset', function () {
    // Two guards, so a stray env flag can never wipe the production database.
    if (! config('services.telegram.public_demo') || ! str_ends_with(DB::connection()->getDatabaseName(), '_demo')) {
        $this->error('demo:reset needs TELEGRAM_PUBLIC_DEMO=true and a database whose name ends in _demo.');

        return 1;
    }

    // CASCADE empties every table referencing users (telegram_users, accounts, transactions, budgets, report logs).
    // Categories, weekly periods and the Telegram offset stay.
    DB::statement('TRUNCATE users RESTART IDENTITY CASCADE');
    $this->info('Demo data wiped.');
})->purpose('Wipe all user data of the public demo instance');

if (config('services.telegram.public_demo')) {
    Schedule::command('demo:reset')->dailyAt('00:00')->timezone('Asia/Jakarta');
}

// Monday 08:00 WIB; the following hourly runs only retry failed deliveries (sent ones are skipped).
Schedule::command('report:weekly')
    ->cron('0 8-23 * * 1')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping();
