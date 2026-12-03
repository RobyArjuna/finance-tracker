<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\ReportLog;
use App\Models\TelegramUser;
use App\Models\User;
use App\Reports\ReportFormatter;
use App\Services\ReportService;
use App\Services\TransactionService;
use App\Services\WeeklyReportSender;
use Database\Seeders\CategorySeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ReportTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private int $accountId;

    protected function setUp(): void
    {
        parent::setUp();
        (new CategorySeeder)->run();
        $this->user = User::factory()->create();
        $this->accountId = $this->user->accounts()->create(['name' => 'BCA'])->id;
        config(['services.telegram.token' => 'TEST-TOKEN', 'services.telegram.allowed_ids' => [42]]);
        $this->app->forgetInstance(\App\Services\Telegram\TelegramClient::class);
    }

    public function test_users_removed_from_the_allowlist_get_no_report(): void
    {
        $this->recipient();
        config(['services.telegram.allowed_ids' => [99]]);
        Http::fake();

        $this->assertSame(['sent' => 0, 'skipped' => 0, 'failed' => 0], app(WeeklyReportSender::class)->send(1));
        Http::assertNothingSent();
    }

    private function add(string $type, string $category, int $amount, string $date, ?string $description = null): void
    {
        app(TransactionService::class)->create($this->user, [
            'type' => $type,
            'category_id' => Category::where(['type' => $type, 'name' => $category])->sole()->id,
            'account_id' => $this->accountId,
            'amount' => $amount,
            'transaction_date' => $date,
            'description' => $description,
        ]);
    }

    private function seedWeeks(): void
    {
        // WEEK 00 (23-29 Nov)
        $this->add('expense', 'Makanan', 100000, '2026-11-25');
        $this->add('income', 'Freelance', 500000, '2026-11-29');
        // WEEK 01 (30 Nov - 6 Dec)
        $this->add('income', 'Gaji', 6500000, '2026-11-30', 'gaji');
        $this->add('expense', 'Makanan', 25000, '2026-11-30', 'makan siang');
        $this->add('expense', 'Makanan', 35000, '2026-12-02', 'makan malam');
        $this->add('expense', 'Transportasi', 50000, '2026-12-03', 'bensin');
        $this->add('expense', 'Tagihan', 300000, '2026-12-06', 'listrik'); // Sunday: still WEEK 01
        // WEEK 02
        $this->add('expense', 'Belanja', 999999, '2026-12-07');
    }

    public function test_weekly_summary(): void
    {
        $this->seedWeeks();

        $report = app(ReportService::class)->weekly($this->user, 1);
        $c = $report->current;

        $this->assertSame('WEEK 01', $c->label);
        $this->assertSame('2026-11-30', $c->from->toDateString());
        $this->assertSame('2026-12-06', $c->to->toDateString());
        $this->assertSame(6500000, $c->income);
        $this->assertSame(410000, $c->expense);
        $this->assertSame(6090000, $c->net());
        $this->assertSame(5, $c->count);
        $this->assertSame([
            ['category' => 'Tagihan', 'amount' => 300000],
            ['category' => 'Makanan', 'amount' => 60000],
            ['category' => 'Transportasi', 'amount' => 50000],
        ], $c->expenseBreakdown);
        $this->assertSame('Tagihan', $c->topExpenseCategory()['category']);
        $this->assertSame('listrik', $c->largestExpense->description);

        $this->assertSame('WEEK 00', $report->previous->label);
        $this->assertSame(500000, $report->previous->income);
        $this->assertSame(100000, $report->previous->expense);
    }

    public function test_empty_week(): void
    {
        $c = app(ReportService::class)->weekly($this->user, 10)->current;

        $this->assertSame(0, $c->income);
        $this->assertSame(0, $c->expense);
        $this->assertSame([], $c->expenseBreakdown);
        $this->assertNull($c->largestExpense);
        $this->assertStringContainsString('Tidak ada transaksi', (new ReportFormatter)->format(app(ReportService::class)->weekly($this->user, 10)));
    }

    public function test_monthly_summary_uses_calendar_months(): void
    {
        $this->seedWeeks();

        $report = app(ReportService::class)->monthly($this->user, '2026-12');

        $this->assertSame('Desember 2026', $report->current->label);
        $this->assertSame(0, $report->current->income); // salary was on 30 Nov
        $this->assertSame(35000 + 50000 + 300000 + 999999, $report->current->expense);
        $this->assertSame('November 2026', $report->previous->label);
        $this->assertSame(500000 + 6500000, $report->previous->income);
        $this->assertSame(100000 + 25000, $report->previous->expense);
    }

    public function test_monthly_previous_month_does_not_overflow(): void
    {
        $report = app(ReportService::class)->monthly($this->user, '2027-03');

        $this->assertSame('2027-02-01', $report->previous->from->toDateString());
        $this->assertSame('2027-02-28', $report->previous->to->toDateString());
    }

    public function test_formatted_weekly_report(): void
    {
        $this->seedWeeks();

        $text = (new ReportFormatter)->format(app(ReportService::class)->weekly($this->user, 1));

        $this->assertStringContainsString('WEEK 01', $text);
        $this->assertStringContainsString('30 Nov 2026 – 6 Des 2026', $text);
        $this->assertStringContainsString('Pemasukan: <b>Rp 6.500.000</b>', $text);
        $this->assertStringContainsString('Pengeluaran: <b>Rp 410.000</b>', $text);
        $this->assertStringContainsString('Arus kas bersih: <b>Rp 6.090.000</b>', $text);
        $this->assertStringContainsString('• Tagihan: Rp 300.000 (73%)', $text);
        $this->assertStringContainsString('• Makanan: Rp 60.000 (15%)', $text);
        $this->assertStringContainsString('Kategori terbesar: <b>Tagihan</b>', $text);
        $this->assertStringContainsString('Transaksi terbesar: <b>Rp 300.000</b> — listrik, Tagihan (6 Des)', $text);
        $this->assertStringContainsString('Dibanding WEEK 00', $text);
        $this->assertStringContainsString('Pengeluaran: naik Rp 310.000 (+310%) → Rp 410.000', $text);
    }

    public function test_rupiah_format(): void
    {
        $this->assertSame('Rp 0', ReportFormatter::rupiah(0));
        $this->assertSame('Rp 1.250.000', ReportFormatter::rupiah(1250000));
        $this->assertSame('-Rp 50.000', ReportFormatter::rupiah(-50000));
    }

    public function test_user_text_is_html_escaped(): void
    {
        $this->add('expense', 'Makanan', 1000, '2026-12-01', '<b>bold</b> & co');

        $text = (new ReportFormatter)->format(app(ReportService::class)->weekly($this->user, 1));

        $this->assertStringContainsString('&lt;b&gt;bold&lt;/b&gt; &amp; co', $text);
    }

    // --- automatic delivery ---

    private function recipient(): TelegramUser
    {
        return TelegramUser::create(['user_id' => $this->user->id, 'telegram_id' => 42, 'chat_id' => 4242]);
    }

    public function test_weekly_report_is_sent_and_logged(): void
    {
        $this->seedWeeks();
        $recipient = $this->recipient();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);

        $result = app(WeeklyReportSender::class)->send(1);

        $this->assertSame(['sent' => 1, 'skipped' => 0, 'failed' => 0], $result);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/sendMessage')
            && $r['chat_id'] === 4242
            && $r['parse_mode'] === 'HTML'
            && str_contains($r['text'], 'WEEK 01'));

        $log = ReportLog::sole();
        $this->assertSame($recipient->id, $log->telegram_user_id);
        $this->assertSame('sent', $log->status);
        $this->assertSame('2026-11-30', $log->period_start->toDateString());
        $this->assertSame('2026-12-06', $log->period_end->toDateString());
        $this->assertNotNull($log->sent_at);
    }

    public function test_weekly_report_is_never_sent_twice(): void
    {
        $this->recipient();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);

        app(WeeklyReportSender::class)->send(1);
        $second = app(WeeklyReportSender::class)->send(1);

        $this->assertSame(['sent' => 0, 'skipped' => 1, 'failed' => 0], $second);
        Http::assertSentCount(1);
        $this->assertSame(1, ReportLog::count());
    }

    public function test_failed_delivery_is_retried_and_token_is_not_logged(): void
    {
        $this->recipient();
        Http::fakeSequence('api.telegram.org/*')
            ->push(['ok' => false, 'description' => 'Bad Gateway'], 502)
            ->push(['ok' => true, 'result' => []]);

        $first = app(WeeklyReportSender::class)->send(1);
        $log = ReportLog::sole();
        $this->assertSame(['sent' => 0, 'skipped' => 0, 'failed' => 1], $first);
        $this->assertSame('failed', $log->status);
        $this->assertStringNotContainsString('TEST-TOKEN', $log->error);

        $second = app(WeeklyReportSender::class)->send(1);
        $this->assertSame(['sent' => 1, 'skipped' => 0, 'failed' => 0], $second);
        $this->assertSame(2, $log->fresh()->attempts);
        $this->assertSame('sent', $log->fresh()->status);
    }

    public function test_delivery_stops_after_max_attempts(): void
    {
        $this->recipient();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => false], 500)]);

        for ($i = 0; $i < WeeklyReportSender::MAX_ATTEMPTS + 2; $i++) {
            app(WeeklyReportSender::class)->send(1);
        }

        Http::assertSentCount(WeeklyReportSender::MAX_ATTEMPTS);
    }

    public function test_command_reports_the_previous_week_by_default(): void
    {
        $this->recipient();
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
        Carbon::setTestNow(Carbon::parse('2026-12-07 08:00', 'Asia/Jakarta')); // Monday of WEEK 02

        $this->artisan('report:weekly')->expectsOutputToContain('Week 1: sent 1')->assertSuccessful();

        Http::assertSent(fn (Request $r) => str_contains($r['text'], 'WEEK 01'));
        Carbon::setTestNow();
    }

    public function test_schedule_runs_monday_0800_jakarta(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains($e->command ?? '', 'report:weekly'));

        $this->assertNotNull($event);
        $this->assertSame('0 8-23 * * 1', $event->expression);
        $this->assertSame('Asia/Jakarta', $event->timezone);
        $this->assertSame(
            '2026-12-07 08:00',
            Carbon::instance($event->nextRunDate(Carbon::parse('2026-12-03 10:00', 'Asia/Jakarta')))
                ->setTimezone('Asia/Jakarta')->format('Y-m-d H:i'),
        );
    }
}
