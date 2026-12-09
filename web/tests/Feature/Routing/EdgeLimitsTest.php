<?php

namespace Tests\Feature\Routing;

use App\Models\Account;
use App\Models\AccountIp;
use App\Models\PbxDid;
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

    public function test_only_the_roles_the_installer_grants_may_call_it(): void
    {
        $this->assertFalse((bool) DB::scalar("SELECT has_function_privilege('public', 'softswitch_edge_limits(inet, text, text, text)', 'EXECUTE')"));
        $this->assertFalse((bool) DB::scalar("SELECT has_function_privilege('public', 'softswitch_account_lines(bigint)', 'EXECUTE')"));
    }
}
