<?php

namespace Tests\Feature\Settings;

use App\Jobs\RunReport;
use App\Mail\SummaryReportMail;
use App\Models\Account;
use App\Models\Cdr;
use App\Models\CdrAttempt;
use App\Models\ReportFile;
use App\Models\ReportSchedule;
use App\Models\Trunk;
use App\Models\User;
use App\Services\ReportRunner;
use App\Services\SummaryReport;
use App\Support\Billing;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Settings → Reports → a summary report (totals, top users, problems, abuse, AI analysis). */
class SummaryReportsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Sleep::fake();
        $this->admin = User::factory()->create();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->now = CarbonImmutable::parse('2026-11-10 01:00:00', 'UTC'); // the report covers 9 November (UTC)
    }

    private function form(array $over = []): array
    {
        return ['name' => 'Daily summary', 'kind' => 'summary', 'enabled' => '1', 'frequency' => 'daily', 'timezone' => 'UTC', 'retention_days' => 30,
            'sections' => array_keys(SummaryReport::SECTIONS), 'email_to' => 'noc@example.com', ...$over];
    }

    /** The day's traffic: two customers, a DID call, a scanner, a blocked call. */
    private function traffic(): void
    {
        $acme = Account::factory()->create(['name' => 'Acme', 'code' => 'ACME', 'is_customer' => true]);
        $beta = Account::factory()->create(['name' => 'Beta', 'code' => 'BETA', 'is_customer' => true]);
        $call = fn (array $a) => Cdr::factory()->create(['started_at' => '2026-11-09 14:20:00', 'answered_at' => null, 'billsec' => 0, ...$a]);
        foreach (range(1, 3) as $i) {
            $call(['customer_account_id' => $acme->id, 'direction' => 'carrier', 'answered_at' => '2026-11-09 14:20:05', 'billsec' => 120, 'sell_destination' => 'United Kingdom']);
        }
        $call(['customer_account_id' => $beta->id, 'direction' => 'carrier', 'answered_at' => '2026-11-09 09:00:05', 'billsec' => 60, 'started_at' => '2026-11-09 09:00:00']);
        $call(['customer_account_id' => $beta->id, 'direction' => 'pbx_in', 'answered_at' => '2026-11-09 10:00:05', 'billsec' => 30, 'started_at' => '2026-11-09 10:00:00']);
        $call(['customer_account_id' => $beta->id, 'direction' => 'carrier', 'hangup_cause' => 'blocked_destination', 'sip_code' => 403]);
        $call(['customer_account_id' => null, 'direction' => 'carrier', 'hangup_cause' => 'unknown_customer', 'source_ip' => '203.0.113.66', 'callee' => '1000']);
        $call(['customer_account_id' => null, 'direction' => 'carrier', 'hangup_cause' => 'unknown_customer', 'source_ip' => '203.0.113.66', 'callee' => '1001']);
        $call(['customer_account_id' => $acme->id, 'direction' => 'carrier', 'started_at' => '2026-11-10 00:00:00']); // the next day: not counted
        $call(['customer_account_id' => $acme->id, 'direction' => 'carrier', 'started_at' => '2026-11-08 12:00:00']); // the day before
    }

    public function test_the_figures_cover_the_period(): void
    {
        $this->traffic();
        $data = app(SummaryReport::class)->build(CarbonImmutable::parse('2026-11-09'), CarbonImmutable::parse('2026-11-10'), 'UTC', array_keys(SummaryReport::SECTIONS));

        $t = $data['traffic'];
        $this->assertSame([8, 1, 7, 5, 7.5, 90], [$t['calls'], $t['received'], $t['made'], $t['answered'], $t['minutes'], $t['acd_seconds']]);
        $this->assertSame(['calls' => 1, 'minutes' => 0.0, 'asr' => 0.0], $t['previous_period']);
        $this->assertSame(700.0, $t['change_percent']['calls']);
        $this->assertSame(['Acme (ACME)', 3, 6.0], [$data['top_customers'][0]['customer'], $data['top_customers'][0]['calls'], $data['top_customers'][0]['minutes']]);
        $this->assertSame('United Kingdom', $data['top_destinations'][0]['destination']);
        $this->assertSame('14:00-15:00', $data['busiest_hours']['busiest_hour']);
        $this->assertSame(['ip' => '203.0.113.66', 'attempts' => 2, 'numbers_tried' => 2], $data['abuse']['unknown_sources'][0]);
        $this->assertSame(2, $data['abuse']['unknown_attempts_total']);
        $this->assertSame(['Beta (BETA)', 'blocked_destination', 1], [$data['abuse']['refused_by_customer'][0]['customer'], $data['abuse']['refused_by_customer'][0]['reason'], $data['abuse']['refused_by_customer'][0]['calls']]);
        $this->assertArrayHasKey('billing', $data); // billing is on by default

        // With billing off (Settings → Billing) there's no revenue section.
        Settings::put([Billing::ENABLED => false]);
        $this->assertArrayNotHasKey('billing', app(SummaryReport::class)->build(CarbonImmutable::parse('2026-11-09'), CarbonImmutable::parse('2026-11-10'), 'UTC', ['traffic', 'billing']));
    }

    public function test_carrier_peaks_count_calls_up_at_once_hour_by_hour(): void
    {
        $carrier = Account::factory()->vendor()->create(['name' => 'Vendor', 'code' => 'VEND']);
        $trunk = Trunk::factory()->create(['account_id' => $carrier->id, 'max_channels' => 50, 'max_inbound' => 20]);
        $customer = Account::factory()->create(['is_customer' => true]);
        // Calls out: each attempt on the carrier's trunk, start to end (ringing included).
        $out = function (string $start, string $end) use ($trunk, $customer) {
            $cdr = Cdr::factory()->create(['customer_account_id' => $customer->id, 'direction' => 'carrier', 'started_at' => $start, 'ended_at' => $end]);
            CdrAttempt::create(['cdr_id' => $cdr->id, 'attempt' => 1, 'trunk_id' => $trunk->id, 'started_at' => $start, 'ended_at' => $end]);
        };
        $out('2026-11-08 23:30:00', '2026-11-09 00:30:00'); // already up when the day starts
        $out('2026-11-09 09:50:00', '2026-11-09 10:02:00');
        $out('2026-11-09 10:05:00', '2026-11-09 10:20:00');
        $out('2026-11-09 10:10:00', '2026-11-09 10:30:00');
        $out('2026-11-09 10:15:00', '2026-11-09 10:25:00');
        $out('2026-11-09 11:00:00', '2026-11-09 11:10:00');
        $out('2026-11-09 11:10:00', '2026-11-09 11:20:00'); // starts as the one before ends: not at once
        // A call in to one of the DIDs it provides.
        Cdr::factory()->create(['customer_account_id' => $customer->id, 'vendor_account_id' => $carrier->id, 'direction' => 'pbx_in',
            'started_at' => '2026-11-09 10:12:00', 'ended_at' => '2026-11-09 10:40:00']);

        $day = app(SummaryReport::class)->build(CarbonImmutable::parse('2026-11-09'), CarbonImmutable::parse('2026-11-10'), 'UTC', ['carrier_peaks'])['carrier_peaks'];
        $this->assertCount(1, $day);
        $c = $day[0];
        $this->assertSame(['Vendor (VEND)', 4, '10:00-11:00', 3, 1, 50, 20], [$c['carrier'], $c['peak'], $c['peak_at'], $c['peak_out'], $c['peak_in'], $c['limit_out'], $c['limit_in']]);
        $this->assertCount(24, $c['by_hour']);
        $this->assertSame(['hour' => '10:00-11:00', 'peak' => 4, 'out' => 3, 'in' => 1], $c['by_hour'][10]);
        $this->assertSame([1, 0, 1, 1, 0], [$c['by_hour'][0]['peak'], $c['by_hour'][1]['peak'], $c['by_hour'][9]['peak'], $c['by_hour'][11]['peak'], $c['by_hour'][12]['peak']]);

        // In the report's time zone: 10:00 UTC is 05:00 in Toronto.
        $toronto = app(SummaryReport::class)->build(CarbonImmutable::parse('2026-11-09 05:00'), CarbonImmutable::parse('2026-11-10 05:00'), 'America/Toronto', ['carrier_peaks'])['carrier_peaks'];
        $this->assertSame('05:00-06:00', $toronto[0]['peak_at']);

        // A week: each day's peak and when it was.
        $week = app(SummaryReport::class)->build(CarbonImmutable::parse('2026-11-09'), CarbonImmutable::parse('2026-11-16'), 'UTC', ['carrier_peaks'])['carrier_peaks'][0];
        $this->assertSame('2026-11-09 10:00-11:00', $week['peak_at']);
        $this->assertSame(['day' => '2026-11-09', 'peak' => 4, 'hour' => '10:00-11:00', 'out' => 3, 'in' => 1], $week['by_day'][0]);
        $this->assertCount(7, $week['by_day']);

        // In the report.
        $html = view('reports.summary', ['schedule' => new ReportSchedule(['name' => 'Daily']), 'data' => ['carrier_peaks' => $day],
            'sections' => SummaryReport::SECTIONS, 'periodLabel' => '9 November 2026', 'timezone' => 'UTC', 'host' => 'test', 'analysis' => null, 'aiNote' => null, 'aiLabel' => null])->render();
        $this->assertStringContainsString('peaked at <strong>4</strong> concurrent calls, 10:00-11:00', $html);
    }

    public function test_a_summary_is_made_with_an_ai_analysis_and_emailed(): void
    {
        Mail::fake();
        Settings::put(['mail.host' => 'smtp.example.com', 'mail.from_address' => 'switch@example.com', 'ai.openai_key' => 'sk-test-openai-0123456789abcdef']);
        $this->traffic();
        $this->actingAs($this->admin)->post(route('reports.store'), $this->form(['ai' => 'openai']))->assertSessionHasNoErrors();
        $schedule = ReportSchedule::query()->sole();
        $this->assertSame(['summary', 'openai'], [$schedule->kind, $schedule->aiProvider()]);
        Http::fake(['api.openai.com/*' => Http::response(['model' => 'gpt-5', 'status' => 'completed', 'output' => [['type' => 'message', 'content' => [
            ['type' => 'output_text', 'text' => "## Abuse and security\n**203.0.113.66** is scanning. <script>alert(1)</script>"]]]], 'usage' => ['input_tokens' => 900, 'output_tokens' => 120]])]);

        $this->assertSame(1, app(ReportRunner::class)->runDue($this->now));

        $file = ReportFile::query()->sole();
        $this->assertSame(['daily-summary-2026-11-09.html', 8], [$file->filename, $file->rows]);
        $html = Storage::disk('local')->get($file->path);
        $this->assertStringContainsString('Total number of calls', $html);
        $this->assertStringContainsString('Acme (ACME)', $html);
        $this->assertStringContainsString('<strong>203.0.113.66</strong> is scanning', $html);
        $this->assertStringNotContainsString('<script>', $html); // the AI's text can't inject HTML
        $this->assertStringContainsString('ChatGPT, gpt-5', $html);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r['input'][0]['content'], '"unknown_attempts_total": 2')
            && ! str_contains($r['input'][0]['content'], '"1000"')); // figures, not call records
        Mail::assertSent(SummaryReportMail::class, fn ($m) => $m->hasTo('noc@example.com') && str_contains($m->envelope()->subject, 'Mon 9 Nov 2026'));
        $this->assertNotNull($file->fresh()->emailed_at);

        // Viewed in the browser, locked down.
        $this->actingAs($this->admin)->get(route('reports.files.view', $file))->assertOk()
            ->assertHeader('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'")
            ->assertSee('Total number of calls');
    }

    public function test_the_report_is_still_made_when_the_ai_fails(): void
    {
        Mail::fake();
        Settings::put(['ai.anthropic_key' => 'sk-ant-test-0123456789abcdef']);
        $schedule = ReportSchedule::create(['name' => 'Daily summary', 'kind' => 'summary', 'frequency' => 'daily', 'timezone' => 'UTC', 'retention_days' => 30,
            'options' => ['sections' => ['traffic'], 'ai' => 'anthropic']]);
        Settings::put(['ai.anthropic_key' => null]); // removed after the report was set up

        app(ReportRunner::class)->run($schedule, $this->now);

        $html = Storage::disk('local')->get(ReportFile::query()->sole()->path);
        $this->assertStringContainsString('the API key for it was removed', $html);
        $this->assertStringNotContainsString('Top 5 customers', $html); // only the chosen section
    }

    public function test_summaries_are_validated_and_run_now_uses_the_ai_worker(): void
    {
        Queue::fake();
        $this->actingAs($this->admin)->get(route('reports.create'))->assertInertia(fn (Assert $p) => $p->has('sections', count(SummaryReport::SECTIONS))->where('aiProviders', []));
        $this->actingAs($this->admin)->post(route('reports.store'), $this->form(['sections' => []]))->assertSessionHasErrors('sections');
        $this->actingAs($this->admin)->post(route('reports.store'), $this->form(['ai' => 'openai']))->assertSessionHasErrors('ai'); // no key yet

        Settings::put(['ai.anthropic_key' => 'sk-ant-test-0123456789abcdef']);
        $this->actingAs($this->admin)->post(route('reports.store'), $this->form(['ai' => 'anthropic', 'sections' => ['abuse', 'traffic', 'nope']]))->assertSessionHasErrors('sections.2');
        $this->actingAs($this->admin)->post(route('reports.store'), $this->form(['ai' => 'anthropic', 'sections' => ['abuse', 'traffic']]))->assertSessionHasNoErrors();
        $schedule = ReportSchedule::query()->sole();
        $this->assertSame(['traffic', 'abuse'], $schedule->options['sections']); // in report order
        $this->assertSame('anthropic', $schedule->options['ai']);

        $this->actingAs($this->admin)->post(route('reports.run', $schedule))->assertRedirect();
        Queue::assertPushedOn('ai', RunReport::class);
        $this->actingAs($this->admin)->get(route('reports.index'))->assertInertia(fn (Assert $p) => $p
            ->where('schedules.0.kind', 'summary')->where('schedules.0.ai', 'Claude'));
    }
}
