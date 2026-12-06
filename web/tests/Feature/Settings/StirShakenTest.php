<?php

namespace Tests\Feature\Settings;

use App\Jobs\SyncSwitchConfig;
use App\Models\Account;
use App\Models\User;
use App\Services\StirShaken;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Settings → STIR/SHAKEN: optional signing and verifying, off by default. */
class StirShakenTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/stir-test-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        config(['softswitch.stir_shaken' => true, 'softswitch.freeswitch.stir_dir' => $this->dir]);
        Queue::fake([SyncSwitchConfig::class]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** @return array{0: string, 1: string} a self-signed certificate and its key (PEM) */
    private function credentials(string $type = 'ec', string $cn = 'SHAKEN 1234'): array
    {
        $key = $type === 'ec'
            ? openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'])
            : openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $csr = openssl_csr_new(['commonName' => $cn], $key, ['digest_alg' => 'sha256']);
        $cert = openssl_csr_sign($csr, null, $key, 365, ['digest_alg' => 'sha256']);
        openssl_x509_export($cert, $certPem);
        openssl_pkey_export($key, $keyPem);

        return [$certPem, $keyPem];
    }

    private function save(array $data)
    {
        return $this->actingAs(User::factory()->create())->withSession(['auth.password_confirmed_at' => time()])
            ->put(route('stir-shaken.update'), ['enabled' => '1', ...$data]);
    }

    /** What FreeSWITCH's database role gets for a customer (route.lua's question). */
    private function forCall(Account $account): ?object
    {
        return DB::selectOne('SELECT * FROM softswitch_stir(?)', [$account->id]);
    }

    public function test_it_is_off_by_default_and_the_routing_engine_skips_it(): void
    {
        $customer = Account::factory()->create(['stir_attest' => 'A', 'stir_verify' => 'reject']);

        $this->actingAs(User::factory()->create())->get(route('stir-shaken.edit'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('settings/StirShaken')
                ->where('available', true)->where('settings.enabled', false)->where('signing', false));
        $this->assertNull($this->forCall($customer));
        $this->assertSame([], (new StirShaken)->files());
    }

    public function test_it_cannot_be_turned_on_when_freeswitch_lacks_it(): void
    {
        config(['softswitch.stir_shaken' => false]);

        $this->save([])->assertSessionHasErrors('enabled');
        $this->assertNull(Settings::get('stir.enabled'));
    }

    public function test_signing_needs_a_matching_p256_key_certificate_and_url(): void
    {
        [$cert, $key] = $this->credentials();
        [, $otherKey] = $this->credentials();
        [$rsaCert, $rsaKey] = $this->credentials('rsa');

        $this->save(['certificate' => $cert, 'private_key' => $key])->assertSessionHasErrors('x5u');
        $this->save(['x5u' => 'http://certs.example.com/a.pem', 'certificate' => $cert, 'private_key' => $key])->assertSessionHasErrors('x5u');
        $this->save(['x5u' => 'https://certs.example.com/a.pem', 'certificate' => $cert, 'private_key' => $otherKey])->assertSessionHasErrors('private_key');
        $this->save(['x5u' => 'https://certs.example.com/a.pem', 'certificate' => $rsaCert, 'private_key' => $rsaKey])->assertSessionHasErrors('private_key');
        $this->save(['x5u' => 'https://certs.example.com/a.pem', 'certificate' => 'nonsense', 'private_key' => $key])->assertSessionHasErrors('certificate');
        $this->assertFalse(StirShaken::canSign());

        $this->save(['x5u' => 'https://certs.example.com/a.pem', 'certificate' => $cert, 'private_key' => $key])->assertSessionHasNoErrors();
        $this->assertTrue(StirShaken::canSign());
        $this->assertSame(trim($key), Settings::get('stir.private_key'));
        $raw = DB::table('app_settings')->where('key', 'stir.private_key')->value('value');
        $this->assertStringNotContainsString('PRIVATE KEY', (string) $raw); // encrypted
        Queue::assertPushed(SyncSwitchConfig::class);

        // The key is kept when the form leaves it empty; the page never shows it.
        $this->save(['x5u' => 'https://certs.example.com/b.pem', 'certificate' => $cert])->assertSessionHasNoErrors();
        $this->assertSame(trim($key), Settings::get('stir.private_key'));
        $this->actingAs(User::factory()->create())->get(route('stir-shaken.edit'))
            ->assertInertia(fn (Assert $page) => $page->where('settings.has_key', true)->where('certificate.subject', 'SHAKEN 1234')
                ->where('settings.x5u', 'https://certs.example.com/b.pem'))
            ->assertDontSee('PRIVATE KEY');

        // Clearing the fields stops signing and forgets the key.
        $this->save(['x5u' => '', 'certificate' => '', 'private_key' => ''])->assertSessionHasNoErrors();
        $this->assertFalse(StirShaken::canSign());
        $this->assertNull(Settings::get('stir.private_key'));
    }

    public function test_the_routing_engine_signs_and_verifies_only_what_is_set_up(): void
    {
        [$cert, $key] = $this->credentials();
        [$root] = $this->credentials('ec', 'STI-CA Root');
        $signed = Account::factory()->create(['stir_attest' => 'B', 'stir_verify' => 'reject']);
        $plain = Account::factory()->create();

        $this->save([])->assertSessionHasNoErrors();
        $row = $this->forCall($signed);
        $this->assertNull($row->attest);          // no certificate yet
        $this->assertSame('off', $row->verify);   // no trusted roots yet
        $this->assertNull($this->forCall($plain)->attest);

        $this->save(['x5u' => 'https://certs.example.com/a.pem', 'certificate' => $cert, 'private_key' => $key, 'roots' => $root])->assertSessionHasNoErrors();
        $row = $this->forCall($signed);
        $this->assertSame('B', $row->attest);
        $this->assertSame('reject', $row->verify);
        $this->assertSame('off', $this->forCall($plain)->verify);

        $this->save(['enabled' => '0', 'x5u' => 'https://certs.example.com/a.pem', 'certificate' => $cert, 'roots' => $root])->assertSessionHasNoErrors();
        $this->assertNull($this->forCall($signed));
    }

    public function test_freeswitch_files_are_written_and_removed_when_turned_off(): void
    {
        [$cert, $key] = $this->credentials();
        [$root] = $this->credentials('ec', 'STI-CA Root');
        $this->save(['x5u' => 'https://certs.example.com/a.pem?x=1&y=2', 'certificate' => $cert, 'private_key' => $key, 'roots' => $root])->assertSessionHasNoErrors();

        $stir = new StirShaken;
        $this->assertSame(['written' => 3, 'removed' => 0], $stir->sync());
        $hash = openssl_x509_parse($root)['hash'];
        $this->assertFileExists("{$this->dir}/ca/{$hash}.0");
        $this->assertSame($key, file_get_contents("{$this->dir}/signing.key"));
        $xml = file_get_contents("{$this->dir}/settings.xml");
        $this->assertStringContainsString('<param name="stir-shaken-as-key" value="'.$this->dir.'/signing.key"/>', $xml);
        $this->assertStringContainsString('value="https://certs.example.com/a.pem?x=1&amp;y=2"', $xml);
        $this->assertStringContainsString('<param name="stir-shaken-vs-ca-dir" value="'.$this->dir.'/ca"/>', $xml);
        $this->assertNotNull(simplexml_load_string($xml));
        $this->assertNotNull(Settings::get('stir.files_at'));

        $this->assertSame(['written' => 0, 'removed' => 0], $stir->sync()); // unchanged

        $this->save(['enabled' => '0', 'x5u' => 'https://certs.example.com/a.pem', 'certificate' => $cert, 'roots' => $root])->assertSessionHasNoErrors();
        $this->assertSame(['written' => 0, 'removed' => 3], $stir->sync());
        $this->assertSame([], glob("{$this->dir}/*.*") ?: []);
    }

    public function test_customers_get_the_fields_only_while_it_is_on(): void
    {
        $admin = User::factory()->create();
        $customer = Account::factory()->create(['timezone' => 'UTC']);

        $this->actingAs($admin)->get(route('accounts.edit', $customer))
            ->assertInertia(fn (Assert $page) => $page->where('options.stir', null));

        Settings::put(['stir.enabled' => true]);
        $this->actingAs($admin)->get(route('accounts.edit', $customer))
            ->assertInertia(fn (Assert $page) => $page->where('options.stir.signing', false)->where('account.stir_verify', 'off'));

        $this->actingAs($admin)->put(route('accounts.update', $customer), [
            ...$customer->only(['name', 'code', 'status', 'currency', 'billing_type', 'credit_limit', 'timezone']),
            'status' => $customer->status->value, 'billing_type' => $customer->billing_type->value, 'role' => 'customer',
            'stir_attest' => 'Z', 'stir_verify' => 'always',
        ])->assertSessionHasErrors(['stir_attest', 'stir_verify']);

        $this->actingAs($admin)->put(route('accounts.update', $customer), [
            ...$customer->only(['name', 'code', 'status', 'currency', 'billing_type', 'credit_limit', 'timezone']),
            'status' => $customer->status->value, 'billing_type' => $customer->billing_type->value, 'role' => 'customer',
            'stir_attest' => 'A', 'stir_verify' => 'record',
        ])->assertSessionHasNoErrors();
        $this->assertSame(['A', 'record'], [$customer->fresh()->stir_attest, $customer->fresh()->stir_verify]);
    }
}
