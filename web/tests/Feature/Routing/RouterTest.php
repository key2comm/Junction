<?php

namespace Tests\Feature\Routing;

use App\Models\Account;
use App\Models\AccountIp;
use App\Models\BlockedPrefix;
use App\Models\Gateway;
use App\Models\Rate;
use App\Models\RateDeck;
use App\Models\RoutingPlan;
use App\Models\RoutingPlanRoute;
use App\Models\Trunk;
use App\Services\Ledger;
use App\Services\Router;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The softswitch_route() / softswitch_identify() PostgreSQL functions: the
 * same code FreeSWITCH runs for every call.
 */
class RouterTest extends TestCase
{
    use RefreshDatabase;

    private Account $customer;

    private RoutingPlan $plan;

    private RateDeck $sell;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sell = RateDeck::factory()->create();
        $this->rate($this->sell, '44', '0.050');
        $this->plan = RoutingPlan::factory()->create(['mode' => 'lcr', 'max_attempts' => 3]);
        $this->customer = Account::factory()->create([
            'sell_rate_deck_id' => $this->sell->id,
            'routing_plan_id' => $this->plan->id,
        ]);
        app(Ledger::class)->payment($this->customer, '100', 'Opening balance');
    }

    private function rate(RateDeck $deck, string $prefix, string $rate, array $extra = []): Rate
    {
        return Rate::factory()->for($deck)->create(['prefix' => $prefix, 'rate' => $rate, 'initial_increment' => 60, 'increment' => 60, ...$extra]);
    }

    /** A vendor trunk with one gateway and a buy rate, routed in the plan. */
    private function vendor(string $name, string $buyRate, array $route = [], array $trunk = [], string $prefix = '44'): Trunk
    {
        $deck = RateDeck::factory()->create();
        $this->rate($deck, $prefix, $buyRate);
        $t = Trunk::factory()->create(['name' => $name, 'rate_deck_id' => $deck->id, ...$trunk]);
        Gateway::factory()->for($t)->create(['name' => Str::slug($name).'-gw']);
        RoutingPlanRoute::factory()->create(['routing_plan_id' => $this->plan->id, 'trunk_id' => $t->id, 'prefix' => '', ...$route]);

        return $t;
    }

    private function route(string $number = '442079460000', ?string $uuid = null): array
    {
        return app(Router::class)->route($this->customer->fresh(), $number, $uuid);
    }

    private function order(array $result): array
    {
        return array_map(fn ($a) => $a['gateways'][0]['name'], $result['attempts']);
    }

    public function test_lcr_orders_vendors_by_buy_rate(): void
    {
        $this->vendor('Pricey', '0.030');
        $this->vendor('Cheap', '0.010');
        $this->vendor('Middle', '0.020');

        $result = $this->route('+44 20 7946 0000');

        $this->assertSame('ok', $result['status']);
        $this->assertSame('442079460000', $result['destination']);
        $this->assertSame(['cheap-gw', 'middle-gw', 'pricey-gw'], $this->order($result));
        $this->assertSame('0.050000', $result['sell_rate']);
    }

    public function test_priority_mode_ignores_cost_and_attempts_are_capped(): void
    {
        $this->plan->update(['mode' => 'priority', 'max_attempts' => 2]);
        $this->vendor('First', '0.040', ['priority' => 1]);
        $this->vendor('Second', '0.001', ['priority' => 2]);
        $this->vendor('Third', '0.002', ['priority' => 3]);

        $this->assertSame(['first-gw', 'second-gw'], $this->order($this->route()));
    }

    public function test_weight_mode_spreads_calls_by_weight(): void
    {
        $this->plan->update(['mode' => 'weight', 'max_attempts' => 1]);
        $this->vendor('Heavy', '0.01', ['weight' => 900]);
        $this->vendor('Light', '0.01', ['weight' => 100]);

        $first = collect(range(1, 300))->map(fn () => $this->order($this->route())[0])->countBy();

        $this->assertGreaterThan(200, $first['heavy-gw']);   // ~270 expected
        $this->assertGreaterThan(5, $first['light-gw'] ?? 0); // ~30 expected
    }

    public function test_longest_routed_prefix_wins(): void
    {
        $this->rate($this->sell, '447', '0.090');
        $this->vendor('Anywhere', '0.010', ['prefix' => '']);
        $this->vendor('Mobile', '0.060', ['prefix' => '447'], prefix: '447');

        $this->assertSame(['mobile-gw'], $this->order($this->route('447700900123')));
        $this->assertSame(['anywhere-gw'], $this->order($this->route('442079460000')));
    }

    public function test_numbers_are_formatted_per_trunk(): void
    {
        $this->vendor('Tech', '0.01', trunk: ['tech_prefix' => '777#', 'strip_digits' => 2]);

        $this->assertSame('777#2079460000', $this->route()['attempts'][0]['dial_number']);
    }

    public function test_carrier_rules_change_the_number_sent_to_that_carrier_only(): void
    {
        $this->rate($this->sell, '1868', '0.100');
        $withRule = $this->vendor('Ruled', '0.010', trunk: ['tech_prefix' => '9#', 'strip_digits' => 1], prefix: '1868');
        $this->vendor('Plain', '0.020', prefix: '1868');
        $withRule->carrierRules()->create(['name' => 'Trinidad', 'cut_digits' => '1868', 'add_digits' => '0111868']);

        $attempts = $this->route('18685551234')['attempts'];

        // The rule replaces strip digits; the tech prefix still goes in front. Other carriers are untouched.
        $this->assertSame(['9#01118685551234', '18685551234'], array_column($attempts, 'dial_number'));
        $this->assertSame('9#01118685551234', $withRule->fresh()->formatNumber('18685551234'));
        $this->assertSame('18685551234', $this->route('18685551234')['destination']);
    }

    public function test_the_longest_matching_cut_wins_within_the_length_limits(): void
    {
        $this->rate($this->sell, '1', '0.010');
        $t = $this->vendor('Rules', '0.001', prefix: '1');
        $t->carrierRules()->create(['name' => 'Ten digits', 'cut_digits' => '', 'add_digits' => '1', 'min_length' => 10, 'max_length' => 10]);
        $t->carrierRules()->create(['name' => 'Ottawa', 'cut_digits' => '1613', 'add_digits' => '+1613']);
        $t->carrierRules()->create(['name' => 'Toronto', 'cut_digits' => '1416', 'add_digits' => '001416']);
        $t->carrierRules()->create(['name' => 'Toronto 5', 'cut_digits' => '14165', 'add_digits' => '999', 'max_length' => 10]);
        $t->carrierRules()->create(['name' => 'Off', 'cut_digits' => '141655', 'add_digits' => '888', 'enabled' => false]);
        $sent = fn (string $n) => $this->route($n)['attempts'][0]['dial_number'];

        // Toronto 5 is longer but too long a number for it; Off is disabled; so Toronto.
        $this->assertSame('0014165551234', $sent('14165551234'));
        $this->assertSame('+16135551234', $sent('16135551234'));
        $this->assertSame('11234567890', $sent('1234567890'));     // 10 digits: blank cut, add 1
        $this->assertSame('12025551234', $sent('12025551234'));    // no rule: as dialled
        $t->load('carrierRules');
        $this->assertSame('0014165551234', $t->formatNumber('14165551234'));
        $this->assertSame('11234567890', $t->formatNumber('1234567890'));
    }

    public function test_when_several_rules_match_the_longest_cut_then_the_oldest_wins(): void
    {
        $this->rate($this->sell, '1', '0.010');
        $t = $this->vendor('Many', '0.001', prefix: '1');
        $t->carrierRules()->create(['name' => 'NANP', 'cut_digits' => '1', 'add_digits' => '+1']);
        $t->carrierRules()->create(['name' => 'Toronto', 'cut_digits' => '1416', 'add_digits' => '001416']);
        $t->carrierRules()->create(['name' => '14', 'cut_digits' => '14', 'add_digits' => '7']);
        $t->carrierRules()->create(['name' => 'Ottawa', 'cut_digits' => '1613', 'add_digits' => '8']);
        $t->carrierRules()->create(['name' => 'Ottawa again', 'cut_digits' => '1613', 'add_digits' => '9']);
        $t->load('carrierRules');

        // Three rules match 1416…: the longest cut wins. Two equal cuts: the first made wins.
        foreach (['14165551234' => '0014165551234', '16135551234' => '85551234', '17055551234' => '+17055551234'] as $dialled => $expected) {
            $this->assertSame($expected, $t->formatNumber($dialled), "formatNumber({$dialled})");
            $this->assertSame($expected, $this->route($dialled)['attempts'][0]['dial_number'], "routed {$dialled}");
        }
    }

    public function test_a_service_code_can_be_sent_as_a_full_number(): void
    {
        // 611 matches only a 611 rate, not Australia's 61.
        $this->rate($this->sell, '61', '0.200');
        $this->assertSame('no_sell_rate', $this->route('611')['reason']);

        $this->rate($this->sell, '611', '0');
        $t = $this->vendor('Support', '0', prefix: '611');
        $t->carrierRules()->create(['name' => 'Support', 'cut_digits' => '611', 'add_digits' => '19058507060', 'max_length' => 3]);

        $result = $this->route('611');
        $this->assertSame('ok', $result['status']);
        $this->assertSame('19058507060', $result['attempts'][0]['dial_number']);
    }

    public function test_vendors_costing_more_than_the_sell_rate_are_skipped(): void
    {
        $this->vendor('Loss', '0.080');
        $this->assertSame('negative_margin', $this->route()['reason']);

        $this->vendor('Profit', '0.040');
        $this->assertSame(['profit-gw'], $this->order($this->route()));
    }

    public function test_unusable_trunks_are_skipped(): void
    {
        $this->vendor('Disabled', '0.001', trunk: ['enabled' => false]);
        $noGw = $this->vendor('NoGateway', '0.002');
        $noGw->gateways()->update(['enabled' => false]);
        $this->vendor('DisabledRoute', '0.003', ['enabled' => false]);
        $this->vendor('NoRate', '0.004', prefix: '33');

        $this->assertSame('no_route', $this->route()['reason']);

        $this->vendor('Good', '0.040');
        $this->assertSame(['good-gw'], $this->order($this->route()));
    }

    public function test_gateways_within_a_trunk_are_ordered_by_priority(): void
    {
        $t = $this->vendor('Multi', '0.01');
        $t->gateways()->update(['priority' => 2]);
        Gateway::factory()->for($t)->create(['name' => 'multi-primary', 'priority' => 1]);

        $this->assertSame(['multi-primary', 'multi-gw'], array_column($this->route()['attempts'][0]['gateways'], 'name'));
    }

    public function test_rejections_explain_why(): void
    {
        $this->vendor('V', '0.01');

        $this->assertSame('invalid_number', $this->route('abc')['reason']);
        $this->assertSame('no_sell_rate', $this->route('33123456789')['reason']);

        BlockedPrefix::factory()->create(['account_id' => null, 'prefix' => '4420']);
        $this->assertSame('blocked_destination', $this->route()['reason']);
        BlockedPrefix::query()->delete();

        $this->customer->update(['routing_plan_id' => null]);
        $this->assertSame('no_routing_plan', $this->route()['reason']);
        $this->customer->update(['routing_plan_id' => $this->plan->id, 'status' => 'suspended']);
        $this->assertSame('account_inactive', $this->route()['reason']);
    }

    public function test_dialing_rules_limit_where_a_customer_can_call(): void
    {
        $this->rate($this->sell, '1', '0.010');
        $this->vendor('V', '0.005', prefix: '1');
        $this->vendor('W', '0.01');
        $reason = fn (string $n) => $this->route($n)['reason'];

        // Existing accounts keep calling anywhere.
        $this->assertSame('international', $this->customer->fresh()->dialing_scope);
        $this->assertSame('ok', $this->route()['status']);

        // Canada/USA only: +1 passes (US territories too), the UK and Jamaica (1-876) don't.
        $this->customer->update(['dialing_scope' => 'nanp']);
        $this->assertSame('ok', $this->route('14165550100')['status']);
        $this->assertSame('ok', $this->route('17875550100')['status']); // Puerto Rico
        $this->assertSame('destination_not_allowed', $reason('442079460000'));
        $this->assertSame('destination_not_allowed', $reason('18765550100'));
        $this->assertSame('destination_not_allowed', $reason('99012345'));   // no country at all

        // Chosen countries: the longest prefix decides (Jersey isn't the UK).
        $this->customer->update(['dialing_scope' => 'countries', 'dialing_countries' => ['GB', 'JM']]);
        $this->assertSame('ok', $this->route()['status']);
        $this->assertSame('ok', $this->route('18765550100')['status']);
        $this->assertSame('ok', $this->route('14165550100')['status']);
        $this->assertSame('destination_not_allowed', $reason('441534123456'));
        $this->assertSame('destination_not_allowed', $reason('18095550100')); // Dominican Republic

        // Emergency and non-emergency 3-digit numbers pass every dialing rule (they'd otherwise
        // read as countries: 911 as India, 988 as Iran, 711 as Russia...). Longer numbers don't.
        foreach (['nanp', 'countries'] as $scope) {
            $this->customer->update(['dialing_scope' => $scope, 'dialing_countries' => []]);
            foreach (['211', '311', '511', '711', '811', '911', '933', '988'] as $code) {
                $this->assertNotSame('destination_not_allowed', $reason($code), "{$code} ({$scope})");
            }
            $this->assertSame('destination_not_allowed', $reason('9111'));
            $this->assertSame('destination_not_allowed', $reason('919876543210'));
        }
        $this->rate($this->sell, '911', '0');
        $this->vendor('E', '0', prefix: '911');
        $this->assertSame('ok', $this->route('911')['status']);
        $this->customer->update(['dialing_scope' => 'nanp']);
        // ...and plans' Canada/USA minutes cover them when the call is rated.
        $this->assertTrue(\App\Services\IncludedMinutes::isNanp('911'));
        $this->assertFalse(\App\Services\IncludedMinutes::isNanp('919876543210'));

        $this->assertSame('KZ', DB::scalar("SELECT softswitch_dial_country('77012345678')"));
        $this->assertSame('RU', DB::scalar("SELECT softswitch_dial_country('74951234567')"));
    }

    public function test_service_numbers_only_use_rates_for_the_exact_number(): void
    {
        $this->customer->update(['dialing_scope' => 'nanp']);
        // India (91) is in the tariff and with a cheap carrier; 911 only with the 911 carrier.
        $this->rate($this->sell, '91', '0.10');
        $india = $this->vendor('India', '0.001', prefix: '91');
        $this->assertSame('no_sell_rate', $this->route('911')['reason']); // the tariff has no 911 rate

        $this->rate($this->sell, '911', '0');
        $this->assertSame('no_route', $this->route('911')['reason']); // no carrier has an exact 911 rate

        $emergency = $this->vendor('Emergency', '0.02', prefix: '911');
        $routes = app(\App\Services\Router::class)->route($this->customer->fresh(), '911');
        $this->assertSame([$emergency->id], array_values(array_unique(array_column($routes['attempts'], 'trunk_id'))));
        $this->assertSame('911', $routes['sell_prefix']);

        // 211 isn't an emergency number: a carrier dearer than the tariff is still refused.
        $this->rate($this->sell, '211', '0');
        $this->vendor('Info', '0.02', prefix: '211');
        $this->assertSame('negative_margin', $this->route('211')['reason']);

        // Other numbers still match the longest prefix as before.
        $this->customer->update(['dialing_scope' => 'international']);
        $this->assertSame('91', app(\App\Services\Router::class)->route($this->customer->fresh(), '919876543210')['sell_prefix']);
    }

    public function test_a_customers_blocked_numbers_are_refused_for_that_customer_only(): void
    {
        $this->rate($this->sell, '1', '0.010');
        $this->vendor('V', '0.005', prefix: '1');
        $other = Account::factory()->create(['sell_rate_deck_id' => $this->sell->id, 'routing_plan_id' => $this->plan->id]);
        app(Ledger::class)->payment($other, '100', 'Opening balance');

        \App\Models\BlockedNumber::create(['account_id' => $this->customer->id, 'number' => '14165550100', 'direction' => 'both']);
        \App\Models\BlockedNumber::create(['account_id' => $this->customer->id, 'number' => '14165550101', 'direction' => 'inbound']);

        $this->assertSame('blocked_number', $this->route('14165550100')['reason']);
        $this->assertSame('blocked_number', $this->route('4165550100')['reason']); // dialled as 10 digits
        $this->assertSame('ok', $this->route('14165550199')['status']);            // only that exact number
        $this->assertSame('ok', $this->route('14165550101')['status']);            // only calls from it are blocked
        $this->assertSame('ok', app(Router::class)->route($other->fresh(), '14165550100')['status']); // other customers can still call it

        // Calls arriving on the customer's DIDs, by caller number (route.lua).
        $blocked = fn (string $caller, ?Account $a = null) => DB::scalar('SELECT softswitch_number_blocked(?, ?, ?)', [($a ?? $this->customer)->id, $caller, 'inbound']);
        $this->assertTrue($blocked('+1 (416) 555-0100'));
        $this->assertTrue($blocked('4165550101'));
        $this->assertFalse($blocked('14165550199'));
        $this->assertFalse($blocked('14165550100', $other));
    }

    public function test_max_duration_comes_from_available_funds_in_whole_increments(): void
    {
        $this->vendor('V', '0.01');
        // $100 at $0.05/min = 2000 minutes, capped at the 4h default.
        $this->assertSame(14400, $this->route()['max_duration']);

        // $0.10 at $0.05/min with 60/60 billing = 120s.
        DB::table('accounts')->where('id', $this->customer->id)->update(['balance' => '0.10']);
        $this->assertSame(120, $this->route()['max_duration']);

        // $0.04 cannot pay for the first 60s increment.
        DB::table('accounts')->where('id', $this->customer->id)->update(['balance' => '0.04']);
        $this->assertSame('insufficient_funds', $this->route()['reason']);

        // Emergency numbers skip the funds check, with no time limit from the balance; 211 doesn't.
        $this->rate($this->sell, '911', '0.05');
        $this->rate($this->sell, '211', '0.05');
        $this->vendor('E', '0.01', prefix: '911');
        $this->vendor('F', '0.01', prefix: '211');
        $this->assertSame(['ok', 14400], [$this->route('911')['status'], $this->route('911')['max_duration']]);
        $this->assertSame('insufficient_funds', $this->route('211')['reason']);

        // Postpaid credit counts as funds.
        $this->customer->update(['credit_limit' => '1']);
        $this->assertSame('ok', $this->route()['status']);
    }

    public function test_concurrent_calls_reserve_funds_and_release_them(): void
    {
        $this->vendor('V', '0.01');
        DB::table('accounts')->where('id', $this->customer->id)->update(['balance' => '0.25']);

        // $0.25 at $0.05/min: the first call may last 5 minutes and reserves all of it.
        $a = (string) Str::uuid();
        $this->assertSame(300, $this->route(uuid: $a)['max_duration']);
        $this->assertSame('insufficient_funds', $this->route(uuid: (string) Str::uuid())['reason']);

        // Retrying the same call doesn't double-reserve.
        $this->assertSame(300, $this->route(uuid: $a)['max_duration']);

        app(Router::class)->release($a);
        $this->assertSame('ok', $this->route(uuid: (string) Str::uuid())['status']);
    }

    public function test_the_international_cap_limits_calls_per_hour(): void
    {
        $this->vendor('V', '0.01');
        $this->rate($this->sell, '1', '0.01');
        $this->vendor('N', '0.001', prefix: '1');
        $this->customer->update(['intl_max_calls_hour' => 2]);
        $call = fn (string $number = '442079460000', ?\DateTimeInterface $at = null) => app(Router::class)
            ->route($this->customer->fresh(), $number, (string) Str::uuid(), $at);

        $this->assertSame(['ok', 'ok'], [$call()['status'], $call()['status']]);
        $refused = $call();
        $this->assertSame(['reject', 'intl_call_cap'], [$refused['status'], $refused['reason']]);
        $this->assertSame(2, DB::table('intl_cap_calls')->count(), 'refused calls are not counted');
        $this->assertSame(2, $this->customer->fresh()->intlCapUsage()['calls'], 'shown on the account page');

        // Canada/USA calls are neither counted nor capped.
        $this->assertSame('ok', $call('12125550100')['status']);
        $this->assertSame(2, DB::table('intl_cap_calls')->count());

        // An hour later the calls no longer count.
        $this->assertSame('ok', $call(at: now()->addMinutes(61))['status']);

        // No cap: nothing is recorded.
        $this->customer->update(['intl_max_calls_hour' => null]);
        DB::table('intl_cap_calls')->delete();
        $this->assertSame('ok', $call()['status']);
        $this->assertSame(0, DB::table('intl_cap_calls')->count());
    }

    public function test_the_international_cap_limits_spend_per_hour(): void
    {
        $this->vendor('V', '0.01');
        // $0.50 an hour at $0.05/min (60/60): a call may last 10 minutes.
        $this->customer->update(['intl_max_spend_hour' => '0.50']);
        $start = now();
        $call = fn (\DateTimeInterface $at, ?string $uuid = null) => app(Router::class)
            ->route($this->customer->fresh(), '442079460000', $uuid ?? (string) Str::uuid(), $at);

        $first = (string) Str::uuid();
        $this->assertSame(600, $call($start, $first)['max_duration']);
        // Calls up at the same time are each checked against what has been spent so far.
        $this->assertSame(600, $call($start)['max_duration']);

        // Five minutes on, both calls have cost $0.25: the cap is reached.
        $this->assertSame('intl_spend_cap', $call($start->copy()->addMinutes(5))['reason']);

        // The first call ended after 2 minutes ($0.10): $0.15 is left, 3 minutes.
        DB::table('intl_cap_calls')->where('uuid', $first)->update(['spent' => '0.10']);
        $this->assertSame(180, $call($start->copy()->addMinutes(5))['max_duration']);

        // Not enough left for the first minute.
        DB::table('intl_cap_calls')->where('uuid', $first)->update(['spent' => '0.21']);
        $this->assertSame('intl_spend_cap', $call($start->copy()->addMinutes(5))['reason']);

        // The cap works with the built-in billing off too.
        DB::table('intl_cap_calls')->delete();
        \App\Support\Settings::put(['billing.enabled' => false]);
        $this->assertSame(600, $call($start)['max_duration']);
    }

    public function test_unposted_usage_counts_against_funds(): void
    {
        $this->vendor('V', '0.01');
        DB::table('accounts')->where('id', $this->customer->id)->update(['balance' => '1.00']);
        DB::table('cdrs')->insert([
            'uuid' => (string) Str::uuid(), 'customer_account_id' => $this->customer->id, 'callee' => '44',
            'started_at' => now(), 'sell_cost' => '0.97', 'posted_at' => null,
        ]);

        $this->assertSame('insufficient_funds', $this->route()['reason']);
    }

    public function test_customers_are_identified_by_ip_and_tech_prefix(): void
    {
        $other = Account::factory()->create(['code' => 'OTHER']);
        AccountIp::factory()->for($this->customer)->create(['ip' => '198.51.100.0/24']);
        AccountIp::factory()->for($other)->create(['ip' => '198.51.100.0/24', 'tech_prefix' => '123#']);
        AccountIp::factory()->for($other)->create(['ip' => '203.0.113.9', 'enabled' => false]);

        $router = app(Router::class);
        $this->assertSame($this->customer->id, $router->identify('198.51.100.7', '442079460000')->account_id);

        $tech = $router->identify('198.51.100.7', '123#442079460000');
        $this->assertSame($other->id, $tech->account_id);
        $this->assertSame('442079460000', $tech->number);

        $this->assertNull($router->identify('203.0.113.9', '44'));   // disabled
        $this->assertNull($router->identify('192.0.2.1', '44'));     // unknown
    }

    public function test_freeswitch_role_can_only_execute_the_routing_functions(): void
    {
        $grants = collect(DB::select(
            "SELECT p.proname FROM pg_proc p WHERE p.proname LIKE 'softswitch_%' AND has_function_privilege('public', p.oid, 'EXECUTE')",
        ))->pluck('proname');

        $this->assertEmpty($grants, 'Routing functions must not be executable by PUBLIC: '.$grants->implode(', '));
    }

    /** Last hour's figures for a trunk (as App\Services\TrunkQuality writes them). */
    private function quality(Trunk $trunk, int $attempts, int $answered, ?int $pdd = null, string $prefix = ''): void
    {
        DB::table('trunk_quality')->updateOrInsert(['trunk_id' => $trunk->id, 'prefix' => $prefix],
            ['attempts' => $attempts, 'answered' => $answered, 'pdd_count' => $pdd ? $attempts : 0, 'pdd_avg' => $pdd, 'updated_at' => now()]);
    }

    public function test_quality_routing_tries_failing_vendors_last(): void
    {
        $cheapButFailing = $this->vendor('Cheap', '0.010');
        $healthy = $this->vendor('Healthy', '0.020');
        $this->quality($cheapButFailing, 100, 2);   // 2% ASR
        $this->quality($healthy, 100, 45);

        // Off (the default): price decides.
        $this->assertSame(['cheap-gw', 'healthy-gw'], $this->order($this->route()));

        $this->plan->update(['quality_routing' => true, 'quality_min_asr' => 10, 'quality_min_attempts' => 30]);
        $result = $this->route();
        $this->assertSame(['healthy-gw', 'cheap-gw'], $this->order($result));    // still tried, just last
        $this->assertFalse($result['attempts'][0]['quality_demoted']);
        $this->assertTrue($result['attempts'][1]['quality_demoted']);

        // Too few attempts to judge: no demotion.
        $this->quality($cheapButFailing, 10, 0);
        $this->assertSame(['cheap-gw', 'healthy-gw'], $this->order($this->route()));
    }

    public function test_quality_routing_uses_pdd_and_destination_figures(): void
    {
        $slow = $this->vendor('Slow', '0.010');
        $this->vendor('Fast', '0.020');
        $this->plan->update(['quality_routing' => true, 'quality_max_pdd_ms' => 5000, 'quality_min_attempts' => 30]);

        $this->quality($slow, 100, 40, pdd: 12000);
        $this->assertSame(['fast-gw', 'slow-gw'], $this->order($this->route()));

        // Fine for this destination even though slow overall: destination figures win.
        $this->quality($slow, 50, 25, pdd: 2000, prefix: '44');
        $this->assertSame(['slow-gw', 'fast-gw'], $this->order($this->route()));
    }

    public function test_trunk_quality_is_refreshed_from_recent_attempts(): void
    {
        $t = $this->vendor('Q', '0.01');
        foreach ([[true, 1500], [false, null], [false, 3000]] as [$ok, $pdd]) {
            $cdr = \App\Models\Cdr::factory()->create(['uuid' => (string) Str::uuid(), 'customer_account_id' => $this->customer->id, 'callee' => '44', 'started_at' => now()]);
            $cdr->attemptLog()->create(['attempt' => 1, 'trunk_id' => $t->id, 'buy_prefix' => '44', 'started_at' => now()->subMinutes(5),
                'answered_at' => $ok ? now() : null, 'pdd_ms' => $pdd]);
        }
        app(\App\Services\TrunkQuality::class)->refresh();

        $rows = DB::table('trunk_quality')->where('trunk_id', $t->id)->orderBy('prefix')->get()->keyBy('prefix');
        $this->assertSame(['', '44'], $rows->pluck('prefix')->all());
        $this->assertSame(3, $rows['']->attempts);
        $this->assertSame(1, $rows['44']->answered);
        $this->assertSame(2250, $rows['44']->pdd_avg);
    }
}
