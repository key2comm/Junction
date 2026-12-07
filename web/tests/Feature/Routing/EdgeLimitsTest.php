<?php

namespace Tests\Feature\Routing;

use App\Models\Account;
use App\Models\AccountIp;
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

    public function test_only_the_roles_the_installer_grants_may_call_it(): void
    {
        $this->assertFalse((bool) DB::scalar("SELECT has_function_privilege('public', 'softswitch_edge_limits(inet, text, text, text)', 'EXECUTE')"));
    }
}
