<?php

namespace Tests\Feature\Settings;

use App\Jobs\ApplyFirewallPolicy;
use App\Jobs\RefreshCountryData;
use App\Models\FirewallEntry;
use App\Models\User;
use App\Services\CountryRanges;
use App\Services\FirewallPolicy;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Settings → Firewall → Countries. */
class CountryBlockingTest extends TestCase
{
    use RefreshDatabase;

    private string $storage;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storage = sys_get_temp_dir().'/ss-geo-'.uniqid();
        File::makeDirectory($this->storage.'/app', 0755, true);
        app()->useStoragePath($this->storage);
        $this->admin = User::factory()->create();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    /**
     * Each registry: 1000 small networks (a registry file with fewer is taken
     * as a failed download), plus the test's own lines.
     */
    private function fakeRegistries(): void
    {
        $responses = [];
        $i = 0;
        foreach (CountryRanges::SOURCES as $registry => $url) {
            $lines = ["2|{$registry}|20261205|99999|19830705|20261205|+0000", "{$registry}|*|ipv4|*|4000|summary"];
            foreach (range(0, 999) as $n) {
                $lines[] = sprintf('%s|FR|ipv4|45.%d.%d.0|256|20100101|allocated|x', strtolower($registry), $i, $n % 256);
                if ($n % 256 === 255) {
                    $i++;
                }
            }
            $i++;
            if ($registry === 'ARIN') {
                $lines[] = 'arin|CA|ipv4|24.0.0.0|768|20000101|assigned|x';      // 24.0.0.0/23 + 24.0.2.0/24
                $lines[] = 'arin|US|ipv4|3.0.0.0|16777216|19940101|allocated|x'; // 3.0.0.0/8
                $lines[] = 'arin|US|ipv6|2600::|12|20060101|allocated|x';
                $lines[] = 'arin|ZZ|ipv4|5.0.0.0|256|20000101|reserved|x';       // not a country
                $lines[] = 'arin|CA|ipv4|6.0.0.0|256|20000101|available|x';      // not in use
            }
            if ($registry === 'APNIC') {
                $lines[] = 'apnic|CN|ipv4|1.0.1.0|768|20110414|allocated|x';     // 1.0.1.0/24 + 1.0.2.0/23
                $lines[] = 'apnic|CN|ipv6|2400:da00::|32|20100101|allocated|x';
            }
            $responses[$url] = Http::response(implode("\n", $lines)."\n");
        }
        Http::fake($responses);
    }

    private function download(): void
    {
        $this->fakeRegistries();
        Queue::fake([ApplyFirewallPolicy::class]);
        (new RefreshCountryData)->handle(app(CountryRanges::class));
    }

    private function asAdmin(string $ip): static
    {
        return $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()])->withServerVariables(['REMOTE_ADDR' => $ip]);
    }

    public function test_ranges_become_cidr_blocks(): void
    {
        $this->assertSame(['1.0.0.0/24'], CountryRanges::rangeToCidrs(ip2long('1.0.0.0'), 256));
        $this->assertSame(['1.0.1.0/24', '1.0.2.0/23'], CountryRanges::rangeToCidrs(ip2long('1.0.1.0'), 768));
        $this->assertSame(['10.0.0.1/32', '10.0.0.2/31', '10.0.0.4/32'], CountryRanges::rangeToCidrs(ip2long('10.0.0.1'), 4));
        $this->assertSame(['0.0.0.0/0'], CountryRanges::rangeToCidrs(0, 1 << 32));
    }

    public function test_the_registries_are_downloaded_and_looked_up(): void
    {
        $this->download();
        $meta = Settings::get(CountryRanges::META);
        $this->assertSame([5007, 4], [$meta['ranges'], $meta['countries']]); // FR, CA, US, CN; ZZ and "available" skipped

        $ranges = app(CountryRanges::class);
        $this->assertSame('CA', $ranges->lookup('24.0.2.9'));
        $this->assertSame('US', $ranges->lookup('3.200.1.1'));
        $this->assertSame('CN', $ranges->lookup('2400:da00::1'));
        $this->assertSame('US', $ranges->lookup('2600:1f00::5'));
        $this->assertNull($ranges->lookup('6.0.0.1'));
        $this->assertNull($ranges->lookup('192.168.1.1'));
        $this->assertSame(['1.0.1.0/24', '1.0.2.0/23', '2400:da00::/32'], $ranges->networks(['CN']));
        $this->assertSame(['CA' => 'Canada', 'CN' => 'China', 'FR' => 'France', 'US' => 'United States'], $ranges->countries());
    }

    public function test_a_failed_download_keeps_the_data_in_use(): void
    {
        $this->download();
        $before = Settings::get(CountryRanges::META);
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['ftp.apnic.net/*' => Http::response('nope', 503), '*' => Http::response("arin|US|ipv4|3.0.0.0|256|x|allocated\n")]);
        (new RefreshCountryData)->handle(app(CountryRanges::class));

        $meta = Settings::get(CountryRanges::META);
        $this->assertSame($before['updated_at'], $meta['updated_at']);
        $this->assertStringContainsString('Downloading the country data failed', $meta['error']);
        $this->assertSame('CN', app(CountryRanges::class)->lookup('1.0.2.1'));
    }

    public function test_blocking_needs_the_data_and_never_blocks_the_admin(): void
    {
        Queue::fake();
        $this->asAdmin('24.0.2.9')->put(route('firewall.countries'), ['mode' => 'block', 'codes' => ['CN']])->assertSessionHasErrors('countries');

        $this->download();
        Queue::fake();
        // Canada is where this admin connects from.
        $this->asAdmin('24.0.2.9')->put(route('firewall.countries'), ['mode' => 'block', 'codes' => ['CN', 'CA']])
            ->assertSessionHasErrors(['countries' => 'That would block your own connection (24.0.2.9, registered in Canada). Add your address to the whitelist first.']);
        $this->asAdmin('24.0.2.9')->put(route('firewall.countries'), ['mode' => 'allow', 'codes' => ['US']])->assertSessionHasErrors('countries');
        $this->asAdmin('24.0.2.9')->put(route('firewall.countries'), ['mode' => 'block', 'codes' => ['XX']])->assertSessionHasErrors('countries');
        $this->asAdmin('24.0.2.9')->put(route('firewall.countries'), ['mode' => 'block', 'codes' => []])->assertSessionHasErrors('countries');
        $this->assertSame('off', FirewallPolicy::countries()['mode']);

        // Whitelisted: fine.
        FirewallEntry::create(['list' => 'allow', 'value' => '24.0.2.9']);
        FirewallPolicy::forgetTrusted();
        $this->asAdmin('24.0.2.9')->put(route('firewall.countries'), ['mode' => 'allow', 'codes' => ['US']])->assertSessionHasNoErrors();
        $this->assertSame(['mode' => 'allow', 'codes' => ['US']], FirewallPolicy::countries());
    }

    public function test_blocking_more_must_be_confirmed_and_is_undone_otherwise(): void
    {
        $this->download();
        Queue::fake();

        $this->asAdmin('24.0.2.9')->put(route('firewall.countries'), ['mode' => 'block', 'codes' => ['FR', 'CN']])->assertSessionHasNoErrors();
        $pending = FirewallPolicy::pending();
        $this->assertSame('Block China, France', $pending['what']);
        $this->assertSame(['mode' => 'off', 'codes' => []], $pending['fallback_countries']);
        Queue::assertPushed(ApplyFirewallPolicy::class, fn ($j) => $j->confirm);

        // The helper gets the countries' networks.
        $input = FirewallPolicy::helperInput();
        $this->assertStringContainsString("geo-mode block\ngeo 45.0.0.0/24\n", $input);
        $this->assertStringContainsString("\ngeo 1.0.1.0/24\ngeo 1.0.2.0/23\ngeo 2400:da00::/32\n", $input);
        $this->assertStringNotContainsString('geo 24.0.', $input); // Canada isn't blocked

        // Nobody confirms: undone, and the countries go back to off.
        $this->travel(4)->minutes();
        FirewallPolicy::finalizeExpired();
        $this->assertSame(['mode' => 'off', 'codes' => []], FirewallPolicy::countries());
        $this->assertStringNotContainsString('geo', FirewallPolicy::helperInput());

        // Confirmed this time; then unblocking one is applied straight away.
        $this->asAdmin('24.0.2.9')->put(route('firewall.countries'), ['mode' => 'block', 'codes' => ['FR', 'CN']]);
        $this->asAdmin('24.0.2.9')->post(route('firewall.confirm'))->assertSessionHasNoErrors();
        Queue::fake();
        $this->asAdmin('24.0.2.9')->put(route('firewall.countries'), ['mode' => 'block', 'codes' => ['CN']])->assertSessionHasNoErrors();
        $this->assertNull(FirewallPolicy::pending());
        Queue::assertPushed(ApplyFirewallPolicy::class, fn ($j) => ! $j->confirm);
        $this->assertSame(['mode' => 'block', 'codes' => ['CN']], FirewallPolicy::countries());

        // Allowing fewer countries tightens too.
        $this->asAdmin('24.0.2.9')->put(route('firewall.countries'), ['mode' => 'off']);
        $this->assertNull(FirewallPolicy::pending());
        $this->asAdmin('24.0.2.9')->put(route('firewall.countries'), ['mode' => 'allow', 'codes' => ['CA', 'US']]);
        $this->asAdmin('24.0.2.9')->post(route('firewall.confirm'));
        $this->asAdmin('24.0.2.9')->put(route('firewall.countries'), ['mode' => 'allow', 'codes' => ['CA']]);
        $this->assertSame('Allow only Canada', FirewallPolicy::pending()['what']);
    }

    public function test_the_page_shows_the_countries(): void
    {
        $this->download();
        Settings::put([FirewallPolicy::COUNTRIES => ['mode' => 'block', 'codes' => ['CN']]]);
        $this->asAdmin('24.0.2.9')->get(route('firewall.index'))->assertInertia(fn (Assert $p) => $p->component('settings/Firewall')
            ->where('countries', ['mode' => 'block', 'codes' => ['CN']])
            ->where('you.country', ['code' => 'CA', 'name' => 'Canada'])
            ->where('countryList.CN', 'China')
            ->where('countryData.available', true));

        Queue::fake();
        $this->asAdmin('24.0.2.9')->post(route('firewall.countries.data'));
        Queue::assertPushed(RefreshCountryData::class);
        $this->assertTrue(Settings::get(CountryRanges::META)['downloading']);
    }
}
