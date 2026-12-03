<?php

namespace App\Services;

use App\Models\ReportLog;
use App\Models\TelegramUser;
use App\Reports\ReportFormatter;
use App\Services\Telegram\TelegramClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Delivers the weekly report once per recipient and period.
 * The report_logs row (unique per recipient/type/period) is locked while sending,
 * so concurrent or repeated runs never deliver twice; failed sends are retried by the next run.
 */
class WeeklyReportSender
{
    public const MAX_ATTEMPTS = 5;

    public function __construct(
        private readonly ReportService $reports,
        private readonly ReportFormatter $formatter,
        private readonly TelegramClient $telegram,
        private readonly WeeklyPeriodService $periods,
    ) {}

    /** @return array{sent: int, skipped: int, failed: int} */
    public function send(int $week): array
    {
        $result = ['sent' => 0, 'skipped' => 0, 'failed' => 0];
        $period = $this->periods->forNumber($week);

        $recipients = TelegramUser::with('user')
            ->whereIn('telegram_id', config('services.telegram.allowed_ids'))
            ->get();

        foreach ($recipients as $recipient) {
            ReportLog::createOrFirst(
                ['telegram_user_id' => $recipient->id, 'type' => 'weekly', 'period_start' => $period->start_date->toDateString()],
                ['period_end' => $period->end_date->toDateString(), 'weekly_period_id' => $period->id],
            );

            $outcome = DB::transaction(function () use ($recipient, $period, $week) {
                $log = ReportLog::where([
                    'telegram_user_id' => $recipient->id,
                    'type' => 'weekly',
                    'period_start' => $period->start_date->toDateString(),
                ])->lockForUpdate()->sole();

                if ($log->status === 'sent' || $log->attempts >= self::MAX_ATTEMPTS) {
                    return 'skipped';
                }

                try {
                    $text = $this->formatter->format($this->reports->weekly($recipient->user, $week));
                    $this->telegram->sendMessage($recipient->chat_id, $text);
                    $log->fill(['status' => 'sent', 'sent_at' => now(), 'error' => null]);
                    $outcome = 'sent';
                } catch (Throwable $e) {
                    $log->fill(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 1000)]);
                    Log::warning('Weekly report delivery failed', ['report_log_id' => $log->id, 'error' => $log->error]);
                    $outcome = 'failed';
                }

                $log->attempts++;
                $log->save();

                return $outcome;
            });

            $result[$outcome]++;
        }

        return $result;
    }
}
