<?php

namespace Tests\Feature\Settings;

use App\Models\Account;
use App\Models\Alert;
use App\Models\AlertChannel;
use App\Models\Cdr;
use App\Models\User;
use App\Services\AlertEngine;
use App\Support\AdminRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Settings → Alert channels: alerts posted to Slack, Teams and webhooks. */
class AlertChannelsTest extends TestCase
{
    use RefreshDatabase;

    private const SLACK = 'https://hooks.slack.com/services/T000/B000/abcdefghijklmnopWXYZ';

    private const TEAMS = 'https://example.webhook.office.com/webhookb2/abc/IncomingWebhook/def/ghij';

    private const HOOK = 'https://noc.example.com/junction/alerts';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    private function confirmed(): array
    {
        return ['auth.password_confirmed_at' => time()];
    }

    private function channel(array $attrs): AlertChannel
    {
        return AlertChannel::create(['name' => 'C', 'enabled' => true, 'min_severity' => 'warning', 'notify_resolved' => true, ...$attrs]);
    }

    private function refusedCall(): void
    {
        $customer = Account::query()->firstWhere('code', 'CUST') ?? Account::factory()->create(['code' => 'CUST']);
        Cdr::factory()->create(['uuid' => (string) Str::uuid(), 'customer_account_id' => $customer->id, 'callee' => '33', 'destination' => '33144556677',
            'started_at' => now()->subMinutes(2), 'hangup_cause' => 'destination_not_allowed', 'sip_code' => 403]);
    }

    public function test_adding_a_channel_stores_the_address_encrypted_and_sends_a_test(): void
    {
        Http::fake(['hooks.slack.com/*' => Http::response('ok')]);
        $admin = User::factory()->create();

        $this->actingAs($admin)->withSession($this->confirmed())->post(route('alert-channels.store'), [
            'name' => 'NOC Slack', 'type' => 'slack', 'url' => self::SLACK, 'enabled' => true, 'min_severity' => 'critical', 'notify_resolved' => false,
        ])->assertSessionHasNoErrors()->assertRedirect(route('alert-channels.index'));

        $channel = AlertChannel::query()->sole();
        $this->assertNotSame(self::SLACK, DB::table('alert_channels')->value('url'));
        $this->assertSame(self::SLACK, $channel->url);
        $this->assertNull($channel->secret);
        $this->assertTrue($channel->status['ok']);
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::SLACK && str_contains($r['text'], 'Test alert') && str_contains($r['text'], 'NOC Slack'));

        // The page never shows the address itself.
        $this->actingAs($admin)->get(route('alert-channels.index'))->assertInertia(fn (Assert $p) => $p->component('settings/AlertChannels')
            ->has('channels', 1)->where('channels.0.url_hint', 'https://hooks.slack.com/…WXYZ')->missing('channels.0.url'));
        $this->assertStringNotContainsString('abcdefghijklmnop', $this->actingAs($admin)->get(route('alert-channels.index'))->getContent());

        // Editing keeps the address when it's left blank; the type can't change.
        $this->actingAs($admin)->withSession($this->confirmed())->put(route('alert-channels.update', $channel), [
            'name' => 'Ops', 'url' => '', 'enabled' => false, 'min_severity' => 'warning', 'notify_resolved' => true,
        ])->assertSessionHasNoErrors();
        $channel->refresh();
        $this->assertSame(['Ops', self::SLACK, false], [$channel->name, $channel->url, $channel->enabled]);
        $this->actingAs($admin)->withSession($this->confirmed())->put(route('alert-channels.update', $channel), [
            'name' => 'Ops', 'type' => 'webhook', 'min_severity' => 'warning',
        ])->assertSessionHasErrors('type');
    }

    public function test_addresses_are_checked(): void
    {
        $admin = User::factory()->create();
        $post = fn (string $type, string $url) => $this->actingAs($admin)->withSession($this->confirmed())->post(route('alert-channels.store'),
            ['name' => 'X', 'type' => $type, 'url' => $url, 'min_severity' => 'warning']);

        $post('slack', 'https://example.com/services/x')->assertSessionHasErrors('url');
        $post('slack', 'http://hooks.slack.com/services/x')->assertSessionHasErrors('url');
        $post('teams', 'http://example.webhook.office.com/x')->assertSessionHasErrors('url');
        $post('webhook', 'http://169.254.169.254/latest/meta-data')->assertSessionHasErrors('url');
        $post('webhook', 'http://127.0.0.1:8080/x')->assertSessionHasErrors('url');
        $post('webhook', 'http://localhost/x')->assertSessionHasErrors('url');
        $post('webhook', 'http://[::1]/x')->assertSessionHasErrors('url');
        $post('webhook', 'https://user:pass@noc.example.com/x')->assertSessionHasErrors('url');
        $post('webhook', 'ftp://noc.example.com/x')->assertSessionHasErrors('url');
        $this->assertSame(0, AlertChannel::query()->count());
    }

    public function test_only_admins_with_settings_access_manage_channels(): void
    {
        $ops = User::factory()->create(['role' => AdminRole::Operations->value]);
        $this->actingAs($ops)->get(route('alert-channels.index'))->assertRedirect(route('dashboard'));
        $this->actingAs($ops)->withSession($this->confirmed())->post(route('alert-channels.store'), ['name' => 'X', 'type' => 'webhook', 'url' => self::HOOK, 'min_severity' => 'warning'])
            ->assertRedirect();
        $this->assertSame(0, AlertChannel::query()->count());
    }

    public function test_alerts_are_posted_when_they_open_and_resolve(): void
    {
        Http::fake(['*' => Http::response('', 200)]);
        $this->channel(['name' => 'Slack', 'type' => 'slack', 'url' => self::SLACK, 'min_severity' => 'critical']); // warning alerts skip it
        $this->channel(['name' => 'Teams', 'type' => 'teams', 'url' => self::TEAMS, 'notify_resolved' => false]);
        $hook = $this->channel(['name' => 'Hook', 'type' => 'webhook', 'url' => self::HOOK, 'secret' => 'shhh-secret']);
        $this->channel(['name' => 'Off', 'type' => 'webhook', 'url' => 'https://off.example.com/x', 'enabled' => false]);

        $this->refusedCall();
        app(AlertEngine::class)->run();
        app(AlertEngine::class)->run(); // still open: not posted again

        $alert = Alert::query()->sole();
        $sent = Http::recorded();
        $this->assertCount(2, $sent);
        $this->assertSame([self::TEAMS, self::HOOK], $sent->map(fn ($pair) => $pair[0]->url())->all());

        // Teams: an Adaptive Card.
        $card = $sent[0][0]['attachments'][0];
        $this->assertSame('application/vnd.microsoft.card.adaptive', $card['contentType']);
        $this->assertSame('[WARNING] Calls refused: destination not allowed', $card['content']['body'][0]['text']);
        $this->assertSame('Open alerts', $card['content']['actions'][0]['title']);

        // Webhook: JSON, signed with the channel's secret.
        $req = $sent[1][0];
        $this->assertSame('alert.opened', $req->header('X-Junction-Event')[0]);
        $ts = $req->header('X-Junction-Timestamp')[0];
        $this->assertSame('sha256='.hash_hmac('sha256', "{$ts}.{$req->body()}", 'shhh-secret'), $req->header('X-Junction-Signature')[0]);
        $this->assertSame([$alert->id, 'destination_not_allowed', 'warning', 'CUST'], [$req['alert']['id'], $req['alert']['type'], $req['alert']['severity'], $req['alert']['account']['code']]);
        $this->assertTrue($hook->fresh()->status['ok']);

        // The refusals stop: resolved, posted only to the webhook (Teams doesn't want resolutions).
        Cdr::query()->update(['started_at' => now()->subHour()]);
        app(AlertEngine::class)->run();
        $this->assertSame('resolved', $alert->fresh()->status);
        $last = Http::recorded()->last()[0];
        $this->assertCount(3, Http::recorded());
        $this->assertSame([self::HOOK, 'alert.resolved', 'resolved'], [$last->url(), $last['event'], $last['alert']['status']]);
    }

    public function test_resolving_by_hand_is_posted_and_failures_are_shown(): void
    {
        Http::fake(['hooks.slack.com/*' => Http::response('no_service', 404)]);
        $slack = $this->channel(['name' => 'Slack', 'type' => 'slack', 'url' => self::SLACK]);
        $alert = Alert::create(['type' => 'spend_spike', 'key' => 'k', 'severity' => 'critical', 'status' => 'open', 'title' => 'ACME <spent> & more',
            'details' => ['last_hour' => 51, 'numbers' => ['1', '2']], 'opened_at' => now(), 'last_seen_at' => now()]);

        $this->actingAs(User::factory()->create())->post(route('alerts.resolve', $alert));

        $text = Http::recorded()->sole()[0]['text'];
        $this->assertStringContainsString(':white_check_mark: *Resolved: Spend spike*', $text);
        $this->assertStringContainsString('ACME &lt;spent&gt; &amp; more', $text);
        $this->assertStringContainsString('• Numbers: 1, 2', $text);
        $this->assertSame(['ok' => false, 'message' => 'Refused with HTTP 404. The webhook address may have been deleted.'],
            collect($slack->fresh()->status)->only(['ok', 'message'])->all());
    }
}
