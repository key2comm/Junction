<?php

namespace Tests\Feature\Settings;

use App\Jobs\SearchLogs;
use App\Models\Account;
use App\Models\Cdr;
use App\Models\User;
use App\Services\LogSearch;
use App\Support\AdminRole;
use App\Support\Captures;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Settings → Logs: the SIP capture and FreeSWITCH's log, searched on the queue. */
class LogsTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/logs-test-'.uniqid();
        mkdir($this->dir);
        $this->now = CarbonImmutable::now('UTC')->startOfSecond();
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob("{$this->dir}/*") ?: []);
        rmdir($this->dir);
        parent::tearDown();
    }

    /** A raw capture file (Linux cooked v2, as tcpdump -i any writes) of IPv4/UDP packets [seconds ago, src, dst, sport, dport, payload]. */
    private function capture(string $name, array $packets): void
    {
        $out = pack('VvvlVVV', 0xA1B2C3D4, 2, 4, 0, 0, 262144, 276);
        foreach ($packets as [$ago, $src, $dst, $sport, $dport, $payload]) {
            $udp = pack('nnnn', $sport, $dport, 8 + strlen($payload), 0).$payload;
            $ip = pack('CCnnnCCn', 0x45, 0, 20 + strlen($udp), 1, 0, 64, 17, 0).inet_pton($src).inet_pton($dst);
            $frame = str_repeat("\x00", 20).$ip.$udp;
            $out .= pack('VVVV', $this->now->getTimestamp() - $ago, 0, strlen($frame), strlen($frame)).$frame;
        }
        file_put_contents("{$this->dir}/{$name}", $out);
    }

    private function search(): LogSearch
    {
        return new LogSearch($this->dir, "{$this->dir}/freeswitch.log");
    }

    public function test_sip_messages_are_found_by_address_or_text(): void
    {
        $register = "REGISTER sip:switch.example.com SIP/2.0\r\nFrom: <sip:acme.office@switch.example.com>\r\nCall-ID: reg-1\r\n\r\n";
        $this->capture('sip-'.$this->now->subMinutes(3)->format('YmdHis').'.pcap', [
            [120, '198.51.100.50', '192.0.2.1', 5062, 5060, $register],
            [119, '192.0.2.1', '198.51.100.50', 5060, 5062, "SIP/2.0 401 Unauthorized\r\nFrom: <sip:acme.office@switch.example.com>;tag=a1\r\nCall-ID: reg-1\r\n\r\n"],
            [100, '203.0.113.9', '192.0.2.1', 5080, 5080, "OPTIONS sip:192.0.2.1 SIP/2.0\r\nCall-ID: opt\r\n\r\n"],
            [90, '203.0.113.9', '192.0.2.1', 5080, 5080, "\r\n\r\n"], // keep-alive: not SIP
        ]);
        $this->capture('sip-'.$this->now->subDays(2)->format('YmdHis').'.pcap', [[2 * 86400, '198.51.100.50', '192.0.2.1', 5062, 5060, $register]]); // too old

        $byIp = $this->search()->sip('198.51.100.50', 15, $this->now);
        $this->assertSame(['REGISTER sip:switch.example.com SIP/2.0', 'SIP/2.0 401 Unauthorized'], array_column($byIp['messages'], 'summary'));
        $this->assertSame('198.51.100.50:5062', $byIp['messages'][0]['from']);
        $this->assertSame(1, $byIp['files']);

        $this->assertCount(2, $this->search()->sip('ACME.OFFICE', 15, $this->now)['messages']); // the username, any case
        $this->assertCount(3, $this->search()->sip('', 15, $this->now)['messages']);
        $this->assertCount(0, $this->search()->sip('198.51.100.50', 1, $this->now)['messages']); // outside the window
    }

    public function test_a_refused_call_says_why(): void
    {
        $account = Account::factory()->create(['code' => 'ACME01']);
        $cdr = Cdr::factory()->create(['customer_account_id' => $account->id, 'sip_call_id' => 'call-suspended@198.51.100.50',
            'hangup_cause' => 'account_inactive', 'sip_code' => 403, 'attempts' => 0, 'started_at' => $this->now->subMinutes(2)]);
        $routed = Cdr::factory()->create(['customer_account_id' => $account->id, 'sip_call_id' => 'call-routed@198.51.100.50',
            'hangup_cause' => 'NORMAL_TEMPORARY_FAILURE', 'sip_code' => 503, 'attempts' => 1, 'started_at' => $this->now->subMinutes(2)]);
        $routed->attemptLog()->create(['attempt' => 1, 'started_at' => $this->now->subMinutes(2), 'sip_code' => 403, 'hangup_cause' => 'CALL_REJECTED']);
        $response = fn (string $callId, int $code, string $phrase) => "SIP/2.0 {$code} {$phrase}\r\nCall-ID: {$callId}\r\nCSeq: 1 INVITE\r\n\r\n";
        $this->capture('sip-'.$this->now->subMinutes(3)->format('YmdHis').'.pcap', [
            [120, '192.0.2.1', '198.51.100.50', 5080, 5062, $response('call-suspended@198.51.100.50', 403, 'Forbidden')],
            [110, '192.0.2.1', '198.51.100.50', 5080, 5062, $response('call-routed@198.51.100.50', 503, 'Service Unavailable')],
            [100, '203.0.113.7', '192.0.2.1', 5080, 5080, $response("{$routed->uuid}-1abcd", 403, 'Forbidden')], // a carrier's answer to a leg we sent
            [90, '192.0.2.1', '203.0.113.9', 5080, 5062, $response('call-stranger@203.0.113.9', 403, 'Forbidden')], // no call record
            [80, '192.0.2.1', '203.0.113.9', 5080, 5062, $response('call-challenge@203.0.113.9', 401, 'Unauthorized')], // the normal digest challenge
            [70, '198.51.100.50', '192.0.2.1', 5062, 5080, "INVITE sip:1@x SIP/2.0\r\nCall-ID: call-suspended@198.51.100.50\r\n\r\n"], // a request: nothing to explain
        ]);

        $why = collect($this->search()->sip('', 15, $this->now)['messages'])->mapWithKeys(fn ($m) => [preg_match('/Call-ID: (\S+)/', $m['text'], $c) ? $c[1].' '.$m['summary'] : '?' => $m['why']]);

        $this->assertStringContainsString('suspended or closed', $why['call-suspended@198.51.100.50 SIP/2.0 403 Forbidden']);
        $this->assertStringContainsString('(account_inactive)', $why['call-suspended@198.51.100.50 SIP/2.0 403 Forbidden']);
        $this->assertStringContainsString('ACME01', $why['call-suspended@198.51.100.50 SIP/2.0 403 Forbidden']);
        $this->assertStringContainsString('Carriers tried', $why['call-routed@198.51.100.50 SIP/2.0 503 Service Unavailable']);
        $this->assertStringContainsString('403 (CALL_REJECTED)', $why['call-routed@198.51.100.50 SIP/2.0 503 Service Unavailable']);
        $this->assertStringContainsString('A carrier refused our call with 403', $why["{$routed->uuid}-1abcd SIP/2.0 403 Forbidden"]);
        $this->assertStringContainsString('No call record has this Call-ID', $why['call-stranger@203.0.113.9 SIP/2.0 403 Forbidden']);
        $this->assertNull($why['call-challenge@203.0.113.9 SIP/2.0 401 Unauthorized']);
        $this->assertNull($why['call-suspended@198.51.100.50 INVITE sip:1@x SIP/2.0']);
    }

    public function test_freeswitch_log_lines_are_found_with_their_continuation(): void
    {
        $at = fn (int $ago) => $this->now->subSeconds($ago)->setTimezone(LogSearch::serverTimezone())->format('Y-m-d H:i:s').'.123456';
        file_put_contents("{$this->dir}/freeswitch.log", implode("\n", [
            $at(7200).' [WARNING] sofia_reg.c:1734 SIP auth failure (REGISTER) on sofia profile \'internal\' for [acme.office@switch] from ip 198.51.100.50',
            $at(60).' [WARNING] sofia_reg.c:1734 SIP auth failure (REGISTER) on sofia profile \'internal\' for [acme.office@switch] from ip 198.51.100.50',
            // A call's line starts with its UUID: an entry of its own (not part of the match above).
            'f8c106df-7a52-4718-aeed-b2f900e1b22f '.$at(55).' 89.93% [NOTICE] switch_core_session.c:1770 Close Channel sofia/internal/1001',
            $at(50).' [NOTICE] switch_channel.c:1142 New Channel sofia/carrier/14165550100',
            'recv 812 bytes from udp/[198.51.100.50]:5062 at 19:26:01.123456:',
            '   REGISTER sip:switch SIP/2.0',
            $at(40).' [INFO] mod_sofia.c:2310 Something else',
        ])."\n");

        $found = $this->search()->freeswitch('198.51.100.50', 15, $this->now);
        $this->assertTrue($found['readable']);
        $this->assertCount(3, $found['lines']); // the recent auth failure, and the trace lines that mention the IP
        $this->assertStringContainsString('SIP auth failure', $found['lines'][0]);
        $this->assertSame('   REGISTER sip:switch SIP/2.0', $found['lines'][2]);
        $this->assertCount(6, $this->search()->freeswitch('', 15, $this->now)['lines']);
        $this->assertFalse((new LogSearch($this->dir, "{$this->dir}/missing.log"))->freeswitch('', 15)['readable']);
    }

    public function test_a_search_runs_on_the_queue_and_the_page_shows_it(): void
    {
        Queue::fake();
        Settings::put([Captures::ENABLED => true]);
        $admin = User::factory()->create();
        $this->actingAs($admin)->get(route('logs.index'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('settings/Logs')->where('captures', true)->where('search', null));

        $this->actingAs($admin)->post(route('logs.search'), ['source' => 'sip', 'text' => ' 198.51.100.50 ', 'minutes' => 7])->assertSessionHasErrors('minutes');
        $response = $this->actingAs($admin)->post(route('logs.search'), ['source' => 'sip', 'text' => ' 198.51.100.50 ', 'minutes' => 15]);
        $token = (string) str($response->headers->get('Location'))->after('search=');
        Queue::assertPushed(SearchLogs::class, fn ($job) => $job->query === '198.51.100.50' && $job->minutes === 15);
        $this->actingAs($admin)->get(route('logs.index', ['search' => $token]))->assertInertia(fn (Assert $p) => $p->where('search.state', 'searching'));

        // The worker runs it.
        $this->app->instance(LogSearch::class, $this->search());
        (new SearchLogs($token, 'sip', '198.51.100.50', 15))->handle($this->app->make(LogSearch::class));
        $this->actingAs($admin)->get(route('logs.index', ['search' => $token]))->assertInertia(fn (Assert $p) => $p
            ->where('search.state', 'done')->where('search.messages', [])->where('search.files', 0));

        $billing = User::factory()->create(['role' => AdminRole::Billing->value]);
        $this->actingAs($billing)->get(route('logs.index'))->assertRedirect(route('dashboard'));
    }
}
