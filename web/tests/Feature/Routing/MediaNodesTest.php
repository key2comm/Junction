<?php

namespace Tests\Feature\Routing;

use App\Models\Account;
use App\Models\Gateway;
use App\Models\PbxDid;
use App\Models\Trunk;
use App\Services\Freeswitch\EventSocket;
use App\Services\Freeswitch\GatewaySync;
use App\Services\Freeswitch\MediaNodeFiles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

/** Media nodes: more FreeSWITCH servers behind this server's Kamailio. */
class MediaNodesTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/ss-gw-'.Str::random(6);
        mkdir("{$this->dir}/pbx-port", 0777, true);
    }

    protected function tearDown(): void
    {
        array_map('unlink', [...(glob("{$this->dir}/*.xml") ?: []), ...(glob("{$this->dir}/pbx-port/*") ?: [])]);
        @rmdir("{$this->dir}/pbx-port");
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function sync(): void
    {
        (new GatewaySync(Mockery::mock(EventSocket::class)->shouldIgnoreMissing(), $this->dir))->sync();
    }

    /** @return array<string, string> what softswitch_node_files() gives a media node */
    private function nodeFiles(): array
    {
        return collect(DB::select('SELECT * FROM softswitch_node_files()'))->pluck('content', 'name')->all();
    }

    public function test_media_nodes_get_the_carrier_gateways_without_registration(): void
    {
        config(['softswitch.media_nodes' => ['192.0.2.21']]);
        $trunk = Trunk::factory()->create();
        Gateway::factory()->for($trunk)->create(['name' => 'reg-gw', 'register' => true, 'username' => 'acme', 'password' => 'pw']);
        Gateway::factory()->for($trunk)->create(['name' => 'pbx-gw', 'source_port' => 'pbx']);

        $this->sync();

        $files = $this->nodeFiles();
        $this->assertSame(['gateway/reg-gw.xml'], array_keys($files), 'only the carrier profile\'s gateways');
        $this->assertStringContainsString('<param name="register" value="false"/>', $files['gateway/reg-gw.xml']);
        $this->assertStringNotContainsString('expire-seconds', $files['gateway/reg-gw.xml']);
        // This server's own copy still registers.
        $this->assertStringContainsString('<param name="register" value="true"/>', file_get_contents("{$this->dir}/reg-gw.xml"));

        // A gateway turned off disappears from the nodes too.
        Gateway::query()->where('name', 'reg-gw')->update(['enabled' => false]);
        $this->sync();
        $this->assertSame([], $this->nodeFiles());
    }

    public function test_without_media_nodes_nothing_is_published(): void
    {
        config(['softswitch.media_nodes' => ['192.0.2.21']]);
        Gateway::factory()->for(Trunk::factory())->create(['name' => 'gw']);
        $this->sync();
        $this->assertCount(1, $this->nodeFiles());

        config(['softswitch.media_nodes' => []]);
        $this->sync();
        $this->assertSame([], $this->nodeFiles());
    }

    public function test_publishing_only_touches_files_that_changed(): void
    {
        config(['softswitch.media_nodes' => ['192.0.2.21']]);

        $this->assertSame(['written' => 2, 'removed' => 0], MediaNodeFiles::publish('stir', ['signing.key' => 'k', 'ca/abcd1234.0' => 'c']));
        $this->assertSame(['written' => 1, 'removed' => 1], MediaNodeFiles::publish('stir', ['signing.key' => 'k2']));
        $this->assertSame(['written' => 0, 'removed' => 0], MediaNodeFiles::publish('stir', ['signing.key' => 'k2']));
        $this->assertSame(['stir/signing.key' => 'k2'], $this->nodeFiles());
    }

    public function test_kamailio_keeps_calls_to_our_dids_on_this_server(): void
    {
        $customer = Account::factory()->create(['is_customer' => true]);
        PbxDid::create(['account_id' => $customer->id, 'number' => '14165550100', 'destination' => ['type' => 'hangup']]);

        $this->assertTrue((bool) DB::scalar('SELECT softswitch_edge_local(?)', ['14165550100']));
        $this->assertFalse((bool) DB::scalar('SELECT softswitch_edge_local(?)', ['442079460000']));
    }

    public function test_only_the_roles_the_installer_grants_may_call_the_functions(): void
    {
        foreach (['softswitch_edge_local(text)', 'softswitch_node_files()'] as $fn) {
            $this->assertFalse((bool) DB::scalar("SELECT has_function_privilege('public', '{$fn}', 'EXECUTE')"), $fn);
        }
    }

    public function test_media_nodes_may_post_call_records_and_other_hosts_may_not(): void
    {
        config(['softswitch.media_nodes' => ['192.0.2.21'], 'softswitch.internal.user' => 'freeswitch', 'softswitch.internal.password' => 'secret-pw']);
        $post = fn (string $ip) => $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->withHeaders(['Authorization' => 'Basic '.base64_encode('freeswitch:wrong')])
            ->post('/internal/freeswitch/cdr', ['cdr' => '<cdr/>']);

        // A media node gets as far as the password check; anyone else isn't let in at all.
        $post('192.0.2.21')->assertStatus(401);
        $post('192.0.2.99')->assertNotFound();
    }
}
