<?php

namespace Tests\Feature\Routing;

use App\Models\Account;
use App\Models\AccountIp;
use App\Models\PbxDid;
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
        $first = Trunk::factory()->for($provider, 'account')->create(['max_inbound' => 60, 'max_total' => 100, 'inbound_reserve' => 10]);
        $second = Trunk::factory()->for($provider, 'account')->create(['max_total' => 5]); // the carrier's settings are on its first
        PbxDid::create(['account_id' => $customer->id, 'provider_account_id' => $provider->id, 'number' => '14165550100', 'destination' => ['type' => 'hangup']]);

        // A call in: the provider's inbound limit and its bi-directional lines (all 100).
        $this->assertSame(["carrier_in:{$provider->id}|60||", "carrier_total:{$provider->id}|100||"], $this->limits('203.0.113.9', '14165550100'));
        $this->assertSame(100, DB::scalar('SELECT softswitch_carrier_total(?)', [$provider->id]));

        // Calls out: up to 90, keeping 10 for calls in; any trunk of the carrier.
        $lines = DB::select('SELECT * FROM softswitch_carrier_lines(?::bigint[]) ORDER BY trunk_id', ['{'.$first->id.','.$second->id.'}']);
        $this->assertSame([[$first->id, $provider->id, 100, 90], [$second->id, $provider->id, 100, 90]],
            array_map(fn ($r) => [$r->trunk_id, $r->carrier_id, $r->max_total, $r->out_limit], $lines));

        // No combined limit: nothing to count.
        $first->update(['max_total' => null, 'inbound_reserve' => 0]);
        $this->assertSame(["carrier_in:{$provider->id}|60||"], $this->limits('203.0.113.9', '14165550100'));
        $this->assertSame([], DB::select('SELECT * FROM softswitch_carrier_lines(?::bigint[])', ['{'.$first->id.'}']));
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
        $this->assertSame([['in', 20, 20], ['out', 19, 20]], $rows->map(fn ($r) => [$r->direction, $r->calls, $r->max_total])->all());

        // A carrier without the limit (any more): nothing saved.
        $trunk->update(['max_total' => null]);
        DB::table('carrier_overflows')->delete();
        DB::select("SELECT softswitch_carrier_full(?, 'out', 5)", [$provider->id]);
        $this->assertSame(0, DB::table('carrier_overflows')->count());
    }

    public function test_only_the_roles_the_installer_grants_may_call_it(): void
    {
        foreach (['softswitch_carrier_total(bigint)', 'softswitch_carrier_lines(bigint[])', 'softswitch_carrier_full(bigint, text, integer)'] as $f) {
            $this->assertFalse((bool) DB::scalar("SELECT has_function_privilege('public', '{$f}', 'EXECUTE')"), $f);
        }
        $this->assertFalse((bool) DB::scalar("SELECT has_function_privilege('public', 'softswitch_edge_limits(inet, text, text, text)', 'EXECUTE')"));
        $this->assertFalse((bool) DB::scalar("SELECT has_function_privilege('public', 'softswitch_account_lines(bigint)', 'EXECUTE')"));
    }
}
