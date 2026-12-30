<?php

namespace Tests\Feature\Routing;

use App\Jobs\ApplyFirewallPolicy;
use App\Mail\AlertMail;
use App\Models\Account;
use App\Models\Alert;
use App\Models\ApiToken;
use App\Models\Cdr;
use App\Models\FirewallEntry;
use App\Models\Gateway;
use App\Models\Trunk;
use App\Models\User;
use App\Services\AlertEngine;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AlertsTest extends TestCase
{
    use RefreshDatabase;

    private Account $customer;

    private Trunk $trunk;

    private Gateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->customer = Account::factory()->create(['code' => 'CUST']);
        $vendor = Account::factory()->vendor()->create(['code' => 'VEND']);
        $this->trunk = Trunk::factory()->for($vendor, 'account')->create(['name' => 'Main']);
        $this->gateway = Gateway::factory()->for($this->trunk)->create(['name' => 'main-gw']);
    }

    private function cdr(array $attrs = []): Cdr
    {
        return Cdr::factory()->create(['uuid' => (string) Str::uuid(), 'customer_account_id' => $this->customer->id, 'callee' => '44',
            'destination' => '442079460000', 'started_at' => now()->subMinutes(5), ...$attrs]);
    }

    private function attempts(int $n, array $attrs = []): void
    {
        foreach (range(1, $n) as $i) {
            $this->cdr()->attemptLog()->create(['attempt' => 1, 'trunk_id' => $this->trunk->id, 'gateway_id' => $this->gateway->id,
                'started_at' => now()->subMinutes(5)->addSeconds($i), ...$attrs]);
        }
    }

    private function run_(): array
    {
        return app(AlertEngine::class)->run();
    }

    private function rule(string $type, array $set): void
    {
        DB::table('alert_rules')->where('type', $type)->update($set);
    }

    public function test_spend_spike_compares_with_the_customers_usual_spend(): void
    {
        // Usual: 1.68/day for a week = 0.01/hour.
        foreach (range(1, 7) as $d) {
            $this->cdr(['started_at' => now()->subDays($d), 'sell_cost' => '1.68']);
        }
        $this->cdr(['sell_cost' => '49']);
        $this->run_();
        $this->assertSame(0, Alert::query()->count()); // under the 50 minimum

        $this->cdr(['sell_cost' => '2']);
        $this->run_();
        $alert = Alert::query()->sole();
        $this->assertSame('spend_spike', $alert->type);
        $this->assertSame($this->customer->id, $alert->account_id);
        $this->assertEquals(51, $alert->details['last_hour']);
    }

    public function test_fraud_patterns(): void
    {
        // High-cost burst: 20 calls at 1.50/min in 15 minutes.
        foreach (range(1, 20) as $i) {
            $this->cdr(['sell_rate' => '1.50', 'destination' => '882'.$i]);
        }
        // Short-call pattern: 30 answered 5-second calls to one number.
        foreach (range(1, 30) as $i) {
            $this->cdr(['answered_at' => now()->subMinutes(5), 'billsec' => 5, 'destination' => '37491000001']);
        }
        $this->run_();

        $this->assertEqualsCanonicalizing(['high_cost_burst', 'short_call_pattern'], Alert::query()->pluck('type')->all());
        $this->assertSame('37491000001', Alert::query()->where('type', 'short_call_pattern')->value('details')['destination']);
    }

    public function test_new_destinations_need_history(): void
    {
        foreach (range(10, 21) as $p) {
            $this->cdr(['sell_prefix' => (string) $p]);
        }
        $this->run_();
        $this->assertSame(0, Alert::query()->where('type', 'new_destinations')->count()); // brand-new customer: no baseline

        $this->cdr(['sell_prefix' => '44', 'started_at' => now()->subDays(3)]);
        $this->run_();
        $alert = Alert::query()->where('type', 'new_destinations')->sole();
        $this->assertSame(12, $alert->details['count']);
    }

    public function test_alerts_are_announced_once_and_can_suspend_the_customer(): void
    {
        Settings::put(['mail.host' => 'smtp.example.com', 'mail.from_address' => 'alerts@switch.example', 'mail.admin_address' => 'noc@switch.example']);
        $this->rule('spend_spike', ['auto_suspend' => true]);
        $this->cdr(['sell_cost' => '100']);

        $this->run_();
        $this->run_();

        $alert = Alert::query()->sole();
        $this->assertSame('Customer suspended automatically', $alert->action_taken);
        $this->assertSame('suspended', $this->customer->fresh()->status->value);
        Mail::assertSent(AlertMail::class, 1);
        Mail::assertSent(AlertMail::class, fn ($m) => $m->hasTo('noc@switch.example'));

        // Suspended customers are refused by the routing engine.
        $route = DB::selectOne('SELECT reason FROM softswitch_route(?, ?)', [$this->customer->id, '44']);
        $this->assertSame('account_inactive', $route->reason);
    }

    public function test_vendor_alerts_open_and_resolve_themselves(): void
    {
        $this->attempts(20, ['sip_code' => 503, 'hangup_cause' => 'NORMAL_TEMPORARY_FAILURE']);
        $this->rule('vendor_asr_low', ['params' => json_encode(['asr' => 15, 'min_attempts' => 20])]);
        $this->run_();
        $this->assertEqualsCanonicalizing(['gateway_failing', 'vendor_asr_low'], Alert::query()->pluck('type')->all());

        // The gateway recovers.
        $this->attempts(30, ['answered_at' => now(), 'sip_code' => 200]);
        $r = $this->run_();
        $this->assertSame(2, $r['resolved']);
        $this->assertSame(0, Alert::query()->where('status', 'open')->count());
    }

    public function test_refused_calls_are_alerted_once_per_customer_and_resolve(): void
    {
        Settings::put(['mail.host' => 'smtp.example.com', 'mail.from_address' => 'alerts@switch.example', 'mail.admin_address' => 'noc@switch.example']);
        $other = Account::factory()->create(['code' => 'OTHER']);
        $this->cdr(['hangup_cause' => 'destination_not_allowed', 'sip_code' => 403, 'destination' => '33144556677']);
        $this->cdr(['hangup_cause' => 'destination_not_allowed', 'sip_code' => 403, 'destination' => '4930123456']);
        $this->cdr(['hangup_cause' => 'no_sell_rate', 'sip_code' => 503, 'destination' => '8613800000000', 'customer_account_id' => $other->id]);
        $this->cdr(['hangup_cause' => 'no_sell_rate', 'destination' => '611', 'started_at' => now()->subMinutes(40)]); // too long ago

        $this->run_();
        $this->run_(); // still happening: no second email

        $refused = Alert::query()->where('type', 'destination_not_allowed')->sole();
        $this->assertSame([$this->customer->id, 'warning', 2], [$refused->account_id, $refused->severity, $refused->details['calls']]);
        $this->assertStringContainsString('CUST: 2 call(s) refused with 403 destination_not_allowed', $refused->title);
        $this->assertEqualsCanonicalizing(['33144556677', '4930123456'], $refused->details['numbers']);
        $noRate = Alert::query()->where('type', 'no_sell_rate')->sole();
        $this->assertSame([$other->id, 1, ['8613800000000']], [$noRate->account_id, $noRate->details['calls'], $noRate->details['numbers']]);
        Mail::assertSent(AlertMail::class, 2);

        // A threshold: only 3 or more refused calls.
        $this->rule('no_sell_rate', ['params' => json_encode(['minutes' => 15, 'count' => 3])]);
        $this->run_();
        $this->assertSame('resolved', $noRate->fresh()->status);

        // The refusals stop: the alert resolves, and a new one (and email) comes if they start again.
        Cdr::query()->where('hangup_cause', 'destination_not_allowed')->update(['started_at' => now()->subHour()]);
        $this->run_();
        $this->assertSame('resolved', $refused->fresh()->status);
        $this->cdr(['hangup_cause' => 'destination_not_allowed', 'destination' => '33144556677']);
        $this->run_();
        $this->assertSame(2, Alert::query()->where('type', 'destination_not_allowed')->count());
        Mail::assertSent(AlertMail::class, 3);
    }

    public function test_reaching_the_international_cap_opens_a_fraud_alert(): void
    {
        $this->cdr(['hangup_cause' => 'intl_call_cap', 'sip_code' => 403, 'destination' => '33144556677']);
        $this->cdr(['hangup_cause' => 'intl_spend_cap', 'sip_code' => 403, 'destination' => '4930123456']);

        $this->run_();

        $alert = Alert::query()->where('type', 'intl_cap_reached')->sole();
        $this->assertSame([$this->customer->id, 'critical', 2], [$alert->account_id, $alert->severity, $alert->details['calls']]);
        $this->assertStringContainsString('CUST: 2 call(s) refused with 403 intl_', $alert->title);

        // A fraud alert: it stays after the refusals stop, until an admin handles it.
        Cdr::query()->update(['started_at' => now()->subHour()]);
        $this->run_();
        $this->assertSame('open', $alert->fresh()->status);
    }

    public function test_fraud_alerts_stay_until_handled_and_can_recur(): void
    {
        $this->cdr(['sell_cost' => '100']);
        $this->run_();
        DB::table('cdrs')->delete();
        $this->run_();
        $alert = Alert::query()->sole();
        $this->assertSame('open', $alert->status); // condition cleared, but someone should look

        $admin = User::factory()->create();
        $this->actingAs($admin)->post(route('alerts.acknowledge', $alert));
        $this->assertSame('acknowledged', $alert->fresh()->status);
        $this->actingAs($admin)->post(route('alerts.resolve', $alert));
        $this->assertSame('resolved', $alert->fresh()->status);

        $this->cdr(['sell_cost' => '100']);
        $this->run_();
        $this->assertSame(2, Alert::query()->count()); // a new occurrence opens a new alert
    }

    public function test_a_diverting_carrier_is_alerted_until_back_to_normal(): void
    {
        Settings::put(['mail.host' => 'smtp.example.com', 'mail.from_address' => 'alerts@switch.example', 'mail.admin_address' => 'noc@switch.example']);
        $this->trunk->update(['max_total' => 100, 'divert_at_pct' => 85, 'resume_below_pct' => 50]);
        $vendor = $this->trunk->account_id;
        DB::select("SELECT softswitch_carrier_full(?, 'out', 85)", [$vendor]);

        $this->run_();
        $this->run_(); // still diverting: no second email

        $alert = Alert::query()->where('type', 'carrier_lines_full')->sole();
        $this->assertSame([$vendor, $this->trunk->id, 'warning'], [$alert->account_id, $alert->trunk_id, $alert->severity]);
        $this->assertSame('VEND at 85% of its 100 bi-directional lines: new calls out go to other carriers, even at a loss, until under 50%', $alert->title);
        $this->assertSame([100, 85, 50, 85], [$alert->details['bi_directional_lines'], $alert->details['divert_at_percent'],
            $alert->details['back_to_normal_under_percent'], $alert->details['calls_up_when_diverting_started']]);
        Mail::assertSent(AlertMail::class, 1);

        // Calls in refused too: the same alert says so.
        DB::select("SELECT softswitch_carrier_full(?, 'in', 100)", [$vendor]);
        $this->run_();
        $this->assertStringEndsWith('until under 50%; calls in refused too', $alert->fresh()->title);

        // Still diverting an hour later (not a time limit: until the calls fall under 50%).
        DB::table('carrier_overflows')->update(['last_at' => now()->subHour()]);
        $this->run_();
        $this->assertSame('open', $alert->fresh()->status);

        // Back under 50%: resolved.
        DB::select('SELECT softswitch_carrier_normal(?, 49)', [$vendor]);
        $this->run_();
        $this->assertSame('resolved', $alert->fresh()->status);
    }

    public function test_self_test_accounts_are_ignored(): void
    {
        $self = Account::factory()->create(['code' => 'SELFTEST-C']);
        Cdr::factory()->create(['uuid' => (string) Str::uuid(), 'customer_account_id' => $self->id, 'callee' => '44', 'started_at' => now(), 'sell_cost' => '500']);

        $this->run_();
        $this->assertSame(0, Alert::query()->count());
    }

    public function test_rules_page_and_api(): void
    {
        $admin = User::factory()->create();
        $this->actingAs($admin)->put(route('alerts.rules.update', 'spend_spike'), ['enabled' => '1', 'auto_suspend' => '1', 'params' => ['multiplier' => '3', 'min_amount' => '25']])
            ->assertSessionHasNoErrors();
        $rule = DB::table('alert_rules')->where('type', 'spend_spike')->first();
        $this->assertTrue((bool) $rule->auto_suspend);
        $this->assertEquals(['multiplier' => 3, 'min_amount' => 25], json_decode($rule->params, true));

        // Operational rules can't suspend; unknown rules 404; bad numbers rejected.
        $this->actingAs($admin)->put(route('alerts.rules.update', 'gateway_failing'), ['enabled' => '1', 'auto_suspend' => '1', 'params' => ['attempts' => '10']]);
        $this->assertFalse((bool) DB::table('alert_rules')->where('type', 'gateway_failing')->value('auto_suspend'));
        $this->actingAs($admin)->put(route('alerts.rules.update', 'nope'), [])->assertNotFound();
        $this->actingAs($admin)->put(route('alerts.rules.update', 'spend_spike'), ['params' => ['multiplier' => 'x', 'min_amount' => '1']])->assertSessionHasErrors('params.multiplier');

        $this->cdr(['sell_cost' => '100']);
        $this->run_();
        $this->actingAs($admin)->get(route('alerts.index'))->assertInertia(fn (Assert $p) => $p->component('alerts/Index')->has('alerts', 1)->has('rules', count(\App\Services\AlertEngine::RULES))->where('openAlerts', 1));

        [, $plain] = ApiToken::issue('a', ['alerts:read'], User::factory()->create());
        $this->withHeaders(['Authorization' => "Bearer {$plain}"])->getJson('/api/v1/alerts')->assertOk()->assertJsonPath('data.0.type', 'spend_spike');
    }

    private function stranger(string $ip, array $attrs = []): Cdr
    {
        return Cdr::factory()->create(['uuid' => (string) Str::uuid(), 'customer_account_id' => null, 'source_ip' => $ip, 'callee' => '0011442079460000',
            'user_agent' => 'friendly-scanner', 'hangup_cause' => 'unknown_customer', 'sip_code' => 403, 'answered_at' => null, 'billsec' => 0,
            'started_at' => now()->subMinutes(5), ...$attrs]);
    }

    public function test_an_address_that_keeps_calling_without_being_a_customer_is_banned_and_alerted(): void
    {
        Queue::fake();
        foreach (range(1, 3) as $i) {
            $this->stranger('203.0.113.50');
        }
        $this->stranger('203.0.113.60'); // only once
        $this->stranger('203.0.113.70', ['started_at' => now()->subMinutes(30)]); // three, but not in the last 15 minutes
        $this->stranger('203.0.113.70', ['started_at' => now()->subMinutes(31)]);
        $this->stranger('203.0.113.70', ['started_at' => now()->subMinutes(32)]);
        foreach (range(1, 3) as $i) { // a customer's own refused calls are another alert
            $this->cdr(['hangup_cause' => 'unknown_customer', 'source_ip' => '203.0.113.80']);
        }

        $this->run_();

        $ban = FirewallEntry::query()->where('list', 'block')->sole();
        $this->assertSame('203.0.113.50', $ban->value);
        $this->assertSame('SIP Scanning-AUTO', $ban->reason);
        $this->assertEqualsWithDelta(7 * 86400, now()->diffInSeconds($ban->expires_at, false), 5);
        Queue::assertPushed(ApplyFirewallPolicy::class);

        $alert = Alert::query()->where('type', 'sip_scanning')->sole();
        $this->assertSame('sip_scanning:203.0.113.50', $alert->key);
        $this->assertStringContainsString('IP 203.0.113.50 with header User-Agent: friendly-scanner tried 3 calls in 15 minutes and failed', $alert->title);
        $this->assertStringContainsString('SIP Scanning-AUTO', $alert->title);
        $this->assertSame(3, $alert->details['calls']);
        $this->assertSame('friendly-scanner', $alert->details['user_agent']);

        // Run again: no second entry, no second alert.
        $this->run_();
        $this->assertSame(1, FirewallEntry::query()->count());
        $this->assertSame(1, Alert::query()->where('type', 'sip_scanning')->count());
    }

    public function test_trusted_private_and_whitelisted_addresses_are_never_banned(): void
    {
        Queue::fake();
        FirewallEntry::create(['list' => 'allow', 'value' => '203.0.113.90', 'reason' => 'NOC']);
        foreach (['203.0.113.90', '10.1.2.3', '127.0.0.1'] as $ip) {
            foreach (range(1, 3) as $i) {
                $this->stranger($ip);
            }
        }

        $this->run_();

        $this->assertSame(0, FirewallEntry::query()->where('list', 'block')->count());
        $this->assertSame(0, Alert::query()->where('type', 'sip_scanning')->count());
    }
}

