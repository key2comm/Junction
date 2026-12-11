<?php

namespace Tests\Feature\Routing;

use App\Models\Account;
use App\Models\AccountIp;
use App\Models\Gateway;
use App\Models\PbxDid;
use App\Models\Rate;
use App\Models\RateDeck;
use App\Models\RoutingPlan;
use App\Models\RoutingPlanRoute;
use App\Models\Trunk;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** softswitch_edge_limits(): what Kamailio counts for a new call from a carrier. */
class EdgeLimitsTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<string> counter|max_channels|cps_calls|cps_window */
    private function limits(string $ip, string $number): array
    {
        return array_map(fn ($r) => "{$r->counter}|{$r->max_channels}|{$r->cps_calls}|{$r->cps_window}",
            DB::select('SELECT * FROM softswitch_edge_limits(?::inet, ?, ?, ?)', [$ip, $number, '', '']));
    }

    public function test_a_customer_identified_by_ip_and_tech_prefix(): void
    {
        $customer = Account::factory()->create(['is_customer' => true]);
        $customer->forceFill(['max_channels' => 30, 'max_cps' => 2.5])->save();
        AccountIp::factory()->create(['account_id' => $customer->id, 'ip' => '198.51.100.0/24', 'tech_prefix' => '77']);

        $this->assertSame(["customer:{$customer->id}|30|2|1"], $this->limits('198.51.100.20', '77442079460000'));
        // Without the tech prefix it isn't this customer.
        $this->assertSame([], $this->limits('198.51.100.20', '442079460000'));

        // No limits: nothing to count.
        $customer->forceFill(['max_channels' => null, 'max_cps' => null])->save();
        $this->assertSame([], $this->limits('198.51.100.20', '77442079460000'));

        // CPS only, below one a second: 1 call per 5 seconds.
        $customer->forceFill(['max_cps' => 0.2])->save();
        $this->assertSame(["customer:{$customer->id}||1|5"], $this->limits('198.51.100.20', '77442079460000'));
    }

    public function test_burstable_lines_add_to_max_concurrent_calls(): void
    {
        $customer = Account::factory()->create(['is_customer' => true]);
        $customer->forceFill(['max_channels' => 10, 'burst_channels' => 10])->save();
        AccountIp::factory()->create(['account_id' => $customer->id, 'ip' => '198.51.100.0/24', 'tech_prefix' => '77']);

        $this->assertSame(["customer:{$customer->id}|20||"], $this->limits('198.51.100.20', '77442079460000'));
        $this->assertSame(20, DB::scalar('SELECT softswitch_account_lines(?)', [$customer->id]));

        // 0 burstable lines: just Max concurrent calls (never unlimited).
        $customer->forceFill(['burst_channels' => 0])->save();
        $this->assertSame(["customer:{$customer->id}|10||"], $this->limits('198.51.100.20', '77442079460000'));

        // No Max concurrent calls: no limit, burstable lines or not.
        $customer->forceFill(['max_channels' => null, 'burst_channels' => 5])->save();
        $this->assertSame([], $this->limits('198.51.100.20', '77442079460000'));
        $this->assertNull(DB::scalar('SELECT softswitch_account_lines(?)', [$customer->id]));
    }

    public function test_a_call_to_a_did_counts_against_its_customers_lines(): void
    {
        $customer = Account::factory()->create(['is_customer' => true]);
        $customer->forceFill(['max_channels' => 5, 'burst_channels' => 2])->save();
        $provider = Account::factory()->vendor()->create();
        $did = PbxDid::create(['account_id' => $customer->id, 'provider_account_id' => $provider->id, 'number' => '14165550100', 'destination' => ['type' => 'hangup']]);

        // Calls in and out share one count: the same counter as the customer's calls out.
        $this->assertSame(["customer:{$customer->id}|7||"], $this->limits('203.0.113.9', '14165550100'));

        // Refused anyway (banned, deactivated, inactive customer): nothing to count.
        $did->forceFill(['status' => 'banned'])->save();
        $this->assertSame([], $this->limits('203.0.113.9', '14165550100'));
        $did->forceFill(['status' => 'active'])->save();
        $customer->forceFill(['status' => 'suspended'])->save();
        $this->assertSame([], $this->limits('203.0.113.9', '14165550100'));
    }

    public function test_a_carriers_bi_directional_lines_count_calls_in_and_out_together(): void
    {
        $customer = Account::factory()->create(['is_customer' => true]);
        $provider = Account::factory()->vendor()->create();
        $first = Trunk::factory()->for($provider, 'account')->create(['max_inbound' => 60, 'max_total' => 100, 'divert_at_pct' => 85, 'resume_below_pct' => 50]);
        $second = Trunk::factory()->for($provider, 'account')->create(['max_total' => 5]); // the carrier's settings are on its first
        PbxDid::create(['account_id' => $customer->id, 'provider_account_id' => $provider->id, 'number' => '14165550100', 'destination' => ['type' => 'hangup']]);

        // A call in: the provider's inbound limit and its bi-directional lines (all 100).
        $this->assertSame(["carrier_in:{$provider->id}|60||", "carrier_total:{$provider->id}|100||"], $this->limits('203.0.113.9', '14165550100'));
        $this->assertSame(100, DB::scalar('SELECT softswitch_carrier_total(?)', [$provider->id]));

        // Calls out: diverted from 85 calls up, back to normal under 50; any trunk of the carrier.
        $lines = fn (array $ids) => array_map(fn ($r) => [$r->trunk_id, $r->carrier_id, $r->max_total, $r->out_limit, (float) $r->resume_at, $r->diverting],
            DB::select('SELECT * FROM softswitch_carrier_lines(?::bigint[]) ORDER BY trunk_id', ['{'.implode(',', $ids).'}']));
        $this->assertSame([[$first->id, $provider->id, 100, 85, 50.0, false], [$second->id, $provider->id, 100, 85, 50.0, false]], $lines([$first->id, $second->id]));

        // Diverting (all the carrier's trunks) until softswitch_carrier_normal().
        DB::select("SELECT softswitch_carrier_full(?, 'out', 85)", [$provider->id]);
        $this->assertSame([true, true], array_column($lines([$first->id, $second->id]), 5));
        DB::select('SELECT softswitch_carrier_normal(?, 49)', [$provider->id]);
        $this->assertSame([false], array_column($lines([$first->id]), 5));

        // 85% of 10 lines: diverted from 8 calls up (whole lines, in favour of calls in), back under 5.
        $first->update(['max_total' => 10]);
        $this->assertSame([[$first->id, $provider->id, 10, 8, 5.0, false]], $lines([$first->id]));

        // No combined limit: nothing to count.
        $first->update(['max_total' => null]);
        $this->assertSame(["carrier_in:{$provider->id}|60||"], $this->limits('203.0.113.9', '14165550100'));
        $this->assertSame([], DB::select('SELECT * FROM softswitch_carrier_lines(?::bigint[])', ['{'.$first->id.'}']));
    }

    public function test_overflow_offers_the_plans_other_carriers_even_at_a_loss(): void
    {
        $sell = RateDeck::factory()->create(['kind' => 'tariff']);
        Rate::factory()->create(['rate_deck_id' => $sell->id, 'prefix' => '44', 'rate' => '0.010']);
        $plan = RoutingPlan::factory()->create(['mode' => 'lcr', 'max_attempts' => 2]);
        $customer = Account::factory()->create(['is_customer' => true, 'sell_rate_deck_id' => $sell->id, 'routing_plan_id' => $plan->id,
            'billing_type' => 'postpaid', 'credit_limit' => 1000]);
        $carrier = function (string $rate, string $prefix, array $set = []) use ($plan): Trunk {
            $deck = RateDeck::factory()->create(['kind' => 'carrier']);
            Rate::factory()->create(['rate_deck_id' => $deck->id, 'prefix' => '44', 'rate' => $rate]);
            $trunk = Trunk::factory()->for(Account::factory()->vendor(), 'account')->create(['rate_deck_id' => $deck->id, 'enabled' => true, 'strip_digits' => 0, 'tech_prefix' => '', ...$set]);
            Gateway::factory()->for($trunk)->create(['enabled' => true]);
            RoutingPlanRoute::create(['routing_plan_id' => $plan->id, 'prefix' => $prefix, 'trunk_id' => $trunk->id, 'priority' => 1, 'weight' => 100, 'enabled' => true]);

            return $trunk;
        };
        $full = $carrier('0.005', '44', ['max_total' => 10]);   // the usual route, its lines full
        $loss = $carrier('0.030', '44');                         // dearer than the customer pays
        $cheaperLoss = $carrier('0.020', '', ['tech_prefix' => '7']); // the plan's default route
        $carrier('0.001', '33');                                 // not for this number

        // The usual route offers only the profitable carrier...
        $usual = DB::select("SELECT * FROM softswitch_route(?, '442079460000')", [$customer->id]);
        $this->assertSame(['ok', [$full->id]], [$usual[0]->status.($usual[0]->reason ? " {$usual[0]->reason}" : ''), array_values(array_unique(array_column($usual, 'trunk_id')))]);

        // ...overflow offers the others, at a loss, cheapest first, numbers formatted as usual.
        $rows = DB::select('SELECT * FROM softswitch_overflow_route(?, ?, ?::bigint[])', [$customer->id, '442079460000', '{'.$full->id.'}']);
        $this->assertSame([[1, $cheaperLoss->id, '7442079460000'], [2, $loss->id, '442079460000']],
            array_map(fn ($r) => [$r->attempt, $r->trunk_id, $r->dial_number], $rows));

        // No more than the plan's max attempts.
        $plan->update(['max_attempts' => 1]);
        $this->assertCount(1, DB::select('SELECT * FROM softswitch_overflow_route(?, ?, ?::bigint[])', [$customer->id, '442079460000', '{'.$full->id.'}']));
    }

    public function test_full_lines_are_saved_for_the_alert(): void
    {
        $provider = Account::factory()->vendor()->create();
        $trunk = Trunk::factory()->for($provider, 'account')->create(['max_total' => 20]);

        DB::select("SELECT softswitch_carrier_full(?, 'out', 18)", [$provider->id]);
        DB::select("SELECT softswitch_carrier_full(?, 'out', 19)", [$provider->id]);
        DB::select("SELECT softswitch_carrier_full(?, 'in', 20)", [$provider->id]);
        DB::select("SELECT softswitch_carrier_full(?, 'sideways', 20)", [$provider->id]);
        $rows = DB::table('carrier_overflows')->orderBy('direction')->get();
        $this->assertSame([['in', 20, 20, true], ['out', 19, 20, true]], $rows->map(fn ($r) => [$r->direction, $r->calls, $r->max_total, $r->active])->all());
        $since = DB::table('carrier_overflows')->where('direction', 'out')->value('started_at');

        // Back to normal, then diverting again: a new start.
        DB::select('SELECT softswitch_carrier_normal(?, 9)', [$provider->id]);
        $this->assertSame([false, 9], [(bool) DB::table('carrier_overflows')->where('direction', 'out')->value('active'), DB::table('carrier_overflows')->where('direction', 'out')->value('calls')]);
        DB::table('carrier_overflows')->update(['started_at' => now()->subHour()]);
        DB::select("SELECT softswitch_carrier_full(?, 'out', 18)", [$provider->id]);
        $this->assertNotEquals((string) now()->subHour(), (string) DB::table('carrier_overflows')->where('direction', 'out')->value('started_at'));
        $this->assertNotNull($since);

        // A carrier without the limit (any more): nothing saved.
        $trunk->update(['max_total' => null]);
        DB::table('carrier_overflows')->delete();
        DB::select("SELECT softswitch_carrier_full(?, 'out', 5)", [$provider->id]);
        $this->assertSame(0, DB::table('carrier_overflows')->count());
    }

    public function test_only_the_roles_the_installer_grants_may_call_it(): void
    {
        foreach (['softswitch_carrier_total(bigint)', 'softswitch_carrier_lines(bigint[])', 'softswitch_carrier_full(bigint, text, integer)', 'softswitch_carrier_normal(bigint, integer)', 'softswitch_overflow_route(bigint, text, bigint[], timestamptz)'] as $f) {
            $this->assertFalse((bool) DB::scalar("SELECT has_function_privilege('public', '{$f}', 'EXECUTE')"), $f);
        }
        $this->assertFalse((bool) DB::scalar("SELECT has_function_privilege('public', 'softswitch_edge_limits(inet, text, text, text)', 'EXECUTE')"));
        $this->assertFalse((bool) DB::scalar("SELECT has_function_privilege('public', 'softswitch_account_lines(bigint)', 'EXECUTE')"));
    }
}
