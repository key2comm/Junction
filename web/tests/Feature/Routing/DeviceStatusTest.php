<?php

namespace Tests\Feature\Routing;

use App\Models\Account;
use App\Models\Endpoint;
use App\Models\User;
use App\Services\Freeswitch\EventSocket;
use App\Services\Freeswitch\Registrations;
use App\Support\AdminRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\TestCase;

/** Routing → Device status. */
class DeviceStatusTest extends TestCase
{
    use RefreshDatabase;

    /** "sofia xmlstatus profile internal reg" as FreeSWITCH prints it. */
    private const XML = <<<'XML'
        <?xml version="1.0" encoding="ISO-8859-1"?>
        <profile>
          <registrations>
            <registration>
                <call-id>804ea6996d173a991d0c</call-id>
                <user>acme.office@192.0.2.1</user>
                <contact>&quot;&quot; &lt;sip:acme.office@198.51.100.7:5062&gt;</contact>
                <agent>Asterisk PBX 20.5.0</agent>
                <status>Registered(UDP-NAT)(unknown) exp(2026-12-04 16:30:06) expsecs(120)</status>
                <ping-status>Reachable</ping-status>
                <ping-time>0.00</ping-time>
                <host>switch.example.com</host>
                <network-ip>198.51.100.7</network-ip>
                <network-port>5062</network-port>
                <sip-auth-user>Acme.Office</sip-auth-user>
                <sip-auth-realm>switch.example.com</sip-auth-realm>
                <mwi-account>acme.office@192.0.2.1</mwi-account>
            </registration>
          </registrations>
        </profile>
        XML;

    private function freeswitch(?string $output): void
    {
        $esl = $this->createMock(EventSocket::class);
        $output === null
            ? $esl->method('api')->willThrowException(new RuntimeException('Connection refused'))
            : $esl->method('api')->with('sofia xmlstatus profile internal reg')->willReturn($output);
        $this->app->instance(EventSocket::class, $esl);
        // The scheduler's reading; the page itself never asks FreeSWITCH.
        app(Registrations::class)->refresh();
    }

    private function device(Account $customer, string $name, ?string $username, array $over = []): Endpoint
    {
        return Endpoint::create(['account_id' => $customer->id, 'kind' => 'device', 'mode' => 'sending', 'name' => $name, 'enabled' => true,
            'delivery' => 'sip', 'hosts' => $username ? [] : ['pbx.example.com'], 'codecs' => ['PCMU'],
            'sip_username' => $username, 'sip_password' => $username ? Endpoint::generatePassword() : null, ...$over]);
    }

    public function test_registrations_are_read_from_freeswitch(): void
    {
        $regs = Registrations::parse(self::XML);
        $this->assertSame(['acme.office' => [['transport' => 'UDP', 'ip' => '198.51.100.7', 'port' => 5062, 'agent' => 'Asterisk PBX 20.5.0', 'reachable' => true]]], $regs);

        $this->assertSame([], Registrations::parse("<?xml version=\"1.0\"?>\n<profile>\n  <registrations>\n  </registrations>\n</profile>"));
        $this->assertNull(Registrations::parse('Invalid Profile!'));
    }

    public function test_sip_trunk_devices_show_whether_they_are_connected(): void
    {
        $customer = Account::factory()->create(['is_customer' => true, 'name' => 'Acme']);
        $office = $this->device($customer, 'Office PBX', 'acme.office');
        $branch = $this->device($customer, 'Branch PBX', 'acme.branch', ['enabled' => false]);
        $this->device($customer, 'By IP', null); // no SIP trunk: not listed
        $this->freeswitch(self::XML);

        $this->actingAs(User::factory()->create())->get(route('device-status.index'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('endpoints/Status')->where('available', true)->where('problem', null)
                ->has('devices', 2)
                // Not connected first.
                ->where('devices.0.id', $branch->id)->where('devices.0.connected', false)->where('devices.0.enabled', false)
                ->where('devices.1.id', $office->id)->where('devices.1.connected', true)->where('devices.1.account.name', 'Acme')
                ->where('devices.1.registrations.0.ip', '198.51.100.7')->where('devices.1.registrations.0.transport', 'UDP'));
    }

    public function test_status_is_unknown_when_freeswitch_cannot_be_asked(): void
    {
        $customer = Account::factory()->create(['is_customer' => true]);
        $this->device($customer, 'Office PBX', 'acme.office');
        $this->freeswitch(null);

        $this->actingAs(User::factory()->create(['role' => AdminRole::Billing->value]))->get(route('device-status.index'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('available', false)->where('problem', 'freeswitch')->where('devices.0.connected', null));
    }

    public function test_the_scheduler_reads_the_registrations(): void
    {
        $this->freeswitch(self::XML);
        Cache::forget(Registrations::CACHE);

        $this->artisan('schedule:test', ['--name' => 'softswitch:registrations'])->assertSuccessful();

        $this->assertSame(['acme.office'], array_keys(Registrations::latest()['users']));
    }

    public function test_status_is_unknown_when_the_scheduler_stopped_reading(): void
    {
        $customer = Account::factory()->create(['is_customer' => true]);
        $this->device($customer, 'Office PBX', 'acme.office');
        $this->freeswitch(self::XML);

        // Fresh: shown. Then no reading for over a minute: unknown, not "not connected".
        $this->actingAs(User::factory()->create())->get(route('device-status.index'))
            ->assertInertia(fn (Assert $p) => $p->where('devices.0.connected', true));
        $this->travel(Registrations::STALE_SECONDS + 5)->seconds();
        $this->actingAs(User::factory()->create())->get(route('device-status.index'))
            ->assertInertia(fn (Assert $p) => $p->where('available', false)->where('problem', 'stale')->where('devices.0.connected', null));
    }
}
