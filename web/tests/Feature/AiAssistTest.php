<?php

namespace Tests\Feature;

use App\Jobs\RunAiDiagnosis;
use App\Jobs\TestAiKey;
use App\Models\Account;
use App\Models\AiDiagnosis;
use App\Models\Cdr;
use App\Models\User;
use App\Services\Ai\ClaudeClient;
use App\Services\Ai\SipMessages;
use App\Support\AdminRole;
use App\Support\AiSettings;
use App\Support\Settings;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Tests\TestCase;

/** Settings → API Keys, and Call records → a call → Diagnose with AI. */
class AiAssistTest extends TestCase
{
    use RefreshDatabase;

    private const OPENAI_KEY = 'sk-test-openai-0123456789abcdef';

    private const CLAUDE_KEY = 'sk-ant-test-0123456789abcdefWXYZ';

    protected function tearDown(): void
    {
        ClaudeClient::$transporter = null;
        parent::tearDown();
    }

    private function confirmed(): array
    {
        return ['auth.password_confirmed_at' => time()];
    }

    private function cdr(array $over = []): Cdr
    {
        $customer = Account::query()->where('code', 'ACME')->first() ?? Account::factory()->create(['name' => 'Acme', 'code' => 'ACME']);

        return Cdr::query()->create([
            'uuid' => (string) Str::uuid(), 'direction' => 'carrier', 'customer_account_id' => $customer->id, 'caller' => '14165550100',
            'callee' => '442079460000', 'destination' => '442079460000', 'started_at' => now()->subMinutes(5), 'answered_at' => now()->subMinutes(5),
            'ended_at' => now()->subMinutes(4), 'billsec' => 60, 'sip_code' => 200, 'hangup_cause' => 'NORMAL_CLEARING', 'attempts' => 1,
            'source_ip' => '198.51.100.7', ...$over,
        ]);
    }

    /** A classic pcap (Ethernet) of IPv4/UDP packets; a payload over 1400 bytes is sent as two fragments. */
    private function pcap(array $packets): string
    {
        $out = pack('VvvlVVV', 0xA1B2C3D4, 2, 4, 0, 0, 262144, 1);
        foreach ($packets as $i => [$src, $dst, $sport, $dport, $payload]) {
            $udp = pack('nnnn', $sport, $dport, 8 + strlen($payload), 0).$payload;
            $pieces = strlen($udp) > 1400 ? [[0, substr($udp, 0, 1400), true], [1400, substr($udp, 1400), false]] : [[0, $udp, false]];
            foreach ($pieces as [$offset, $data, $more]) {
                $ip = pack('CCnnnCCn', 0x45, 0, 20 + strlen($data), 100 + $i, ($more ? 0x2000 : 0) | intdiv($offset, 8), 64, 17, 0)
                    .inet_pton($src).inet_pton($dst);
                $frame = str_repeat("\x00", 12)."\x08\x00".$ip.$data;
                $out .= pack('VVVV', 1_793_000_000 + $i, 250_000, strlen($frame), strlen($frame)).$frame;
            }
        }

        return $out;
    }

    public function test_api_keys_are_stored_encrypted_and_never_shown(): void
    {
        Queue::fake();
        $admin = User::factory()->create();

        $this->actingAs($admin)->get(route('ai-keys.index'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('settings/ApiKeys')->where('providers.0.id', 'openai')->where('providers.0.configured', false)
                ->where('providers.1.default_model', 'claude-opus-5-5'));

        $this->actingAs($admin)->withSession($this->confirmed())->put(route('ai-keys.update', 'anthropic'), ['key' => 'short'])->assertSessionHasErrors('key');
        $this->actingAs($admin)->withSession($this->confirmed())->put(route('ai-keys.update', 'anthropic'), ['key' => ' '.self::CLAUDE_KEY.' ', 'model' => ''])
            ->assertSessionHasNoErrors()->assertRedirect(route('ai-keys.index'));
        Queue::assertPushedOn('ai', TestAiKey::class, fn ($job) => $job->provider === 'anthropic');

        $this->assertSame(self::CLAUDE_KEY, AiSettings::key('anthropic'));
        $this->assertSame('claude-opus-5-5', AiSettings::model('anthropic'));
        $stored = (string) DB::table('app_settings')->where('key', 'ai.anthropic_key')->value('value');
        $this->assertStringNotContainsString(self::CLAUDE_KEY, $stored);
        $this->actingAs($admin)->get(route('ai-keys.index'))->assertInertia(fn (Assert $p) => $p
            ->where('providers.1.configured', true)->where('providers.1.key_hint', '…WXYZ')
            ->where('providers', fn ($list) => ! str_contains(json_encode($list), self::CLAUDE_KEY)));
        $this->assertStringNotContainsString(self::CLAUDE_KEY, (string) DB::table('audit_logs')->get()->toJson());

        // A model can be changed without pasting the key again.
        $this->actingAs($admin)->withSession($this->confirmed())->put(route('ai-keys.update', 'anthropic'), ['model' => 'claude-sonnet-5-5'])->assertSessionHasNoErrors();
        $this->assertSame([self::CLAUDE_KEY, 'claude-sonnet-5-5'], [AiSettings::key('anthropic'), AiSettings::model('anthropic')]);

        $this->actingAs($admin)->withSession($this->confirmed())->delete(route('ai-keys.destroy', 'anthropic'))->assertRedirect();
        $this->assertNull(AiSettings::key('anthropic'));
        $this->actingAs($admin)->get(route('ai-keys.update', 'nope'))->assertStatus(405);
    }

    public function test_only_admins_with_settings_access_manage_keys(): void
    {
        $billing = User::factory()->create(['role' => AdminRole::Billing->value]);
        $this->actingAs($billing)->get(route('ai-keys.index'))->assertRedirect(route('dashboard'));
        $this->actingAs($billing)->withSession($this->confirmed())->put(route('ai-keys.update', 'openai'), ['key' => self::OPENAI_KEY]);
        $this->assertNull(AiSettings::key('openai'));
    }

    public function test_testing_a_key_records_whether_it_works(): void
    {
        Settings::put(['ai.openai_key' => self::OPENAI_KEY]);
        Http::fake(['api.openai.com/*' => Http::sequence()
            ->push(['model' => 'gpt-5', 'status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'OK']]]],
                'usage' => ['input_tokens' => 20, 'output_tokens' => 2]])
            ->push(['error' => ['message' => 'Incorrect API key provided']], 401)]);

        (new TestAiKey('openai'))->handle();
        $this->assertTrue(AiSettings::status('openai')['ok']);
        $this->assertSame('Connected (gpt-5).', AiSettings::status('openai')['message']);
        Http::assertSent(fn (HttpRequest $r) => $r->hasHeader('Authorization', 'Bearer '.self::OPENAI_KEY) && $r['model'] === 'gpt-5');

        (new TestAiKey('openai'))->handle();
        $this->assertFalse(AiSettings::status('openai')['ok']);
        $this->assertStringContainsString('refused the ChatGPT API key', AiSettings::status('openai')['message']);
    }

    public function test_sip_messages_are_read_from_a_capture(): void
    {
        $invite = "INVITE sip:442079460000@203.0.113.9:5080 SIP/2.0\r\nVia: SIP/2.0/UDP 198.51.100.7:5060\r\nCall-ID: abc@host\r\n"
            .'X-Padding: '.str_repeat('a', 1500)."\r\n\r\nv=0\r\nc=IN IP4 192.168.1.20\r\nm=audio 16420 RTP/AVP 0\r\n";
        $pcap = $this->pcap([
            ['198.51.100.7', '203.0.113.9', 5060, 5080, $invite],
            ['203.0.113.9', '198.51.100.7', 5080, 5060, "SIP/2.0 200 OK\r\nCall-ID: abc@host\r\n\r\n"],
            ['203.0.113.9', '198.51.100.7', 5080, 5060, "\r\n\r\n"], // keep-alive: not SIP
        ]);

        $messages = SipMessages::read($pcap);
        $this->assertCount(2, $messages);
        $this->assertSame(['198.51.100.7:5060', '203.0.113.9:5080', 'UDP'], [$messages[0]['from'], $messages[0]['to'], $messages[0]['transport']]);
        $this->assertStringContainsString('c=IN IP4 192.168.1.20', $messages[0]['text']); // put back together from its two fragments
        $this->assertStringStartsWith('SIP/2.0 200 OK', $messages[1]['text']);
        $this->assertStringContainsString('198.51.100.7:5060 -> 203.0.113.9:5080  (UDP)', SipMessages::text($messages));
        $all = SipMessages::text($messages);
        $this->assertStringContainsString('[1 more SIP message(s) left out', SipMessages::text($messages, strlen($all) - 10));
        $this->assertSame([], SipMessages::read('not a pcap'));
    }

    public function test_a_call_is_diagnosed_and_followed_up(): void
    {
        Queue::fake();
        $admin = User::factory()->create(['name' => 'Sam']);
        $cdr = $this->cdr();

        // No key yet: the call page points to Settings, and nothing can be started.
        $this->actingAs($admin)->get(route('cdrs.show', $cdr->id))->assertInertia(fn (Assert $p) => $p->where('aiProviders', []));
        $this->actingAs($admin)->post(route('cdrs.ai.store', $cdr->id), ['provider' => 'openai'])->assertSessionHasErrors('provider');

        Settings::put(['ai.openai_key' => self::OPENAI_KEY, 'ai.anthropic_key' => self::CLAUDE_KEY]);
        $this->actingAs($admin)->get(route('cdrs.show', $cdr->id))->assertInertia(fn (Assert $p) => $p->where('aiProviders', ['ChatGPT', 'Claude']));
        $this->actingAs($admin)->get(route('cdrs.ai.show', $cdr->id))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('cdrs/Ai')->has('providers', 2)->where('diagnoses', []));

        $this->actingAs($admin)->post(route('cdrs.ai.store', $cdr->id), ['provider' => 'anthropic', 'notes' => 'Customer says no audio.'])
            ->assertRedirect();
        $diagnosis = AiDiagnosis::query()->sole();
        $this->assertSame(['anthropic', 'thinking', 'Customer says no audio.', $admin->id], [$diagnosis->provider, $diagnosis->status, $diagnosis->messages[0]['content'], $diagnosis->user_id]);
        Queue::assertPushedOn('ai', RunAiDiagnosis::class, fn ($job) => $job->diagnosisId === $diagnosis->id);

        // No follow-up while it's answering.
        $this->actingAs($admin)->post(route('cdrs.ai.reply', [$cdr->id, $diagnosis->id]), ['message' => 'And?'])->assertStatus(409);

        $diagnosis->forceFill(['status' => 'done'])->addMessage('assistant', 'The carrier sent no RTP.');
        $this->actingAs($admin)->post(route('cdrs.ai.reply', [$cdr->id, $diagnosis->id]), ['message' => 'What do I ask the carrier?'])->assertRedirect();
        $this->assertSame(['user', 'assistant', 'user'], array_column($diagnosis->fresh()->messages, 'role'));
        $this->assertSame('thinking', $diagnosis->fresh()->status);

        // After a failure: try again, same question.
        $diagnosis->fresh()->forceFill(['status' => 'failed', 'error' => 'Rate limited'])->save();
        $this->actingAs($admin)->post(route('cdrs.ai.retry', [$cdr->id, $diagnosis->id]))->assertRedirect();
        $this->assertSame(['thinking', 3], [$diagnosis->fresh()->status, count($diagnosis->fresh()->messages)]);

        // A diagnosis belongs to its call.
        $other = $this->cdr();
        $this->actingAs($admin)->post(route('cdrs.ai.retry', [$other->id, $diagnosis->id]))->assertNotFound();
        $this->actingAs($admin)->get(route('cdrs.ai.show', $cdr->id))->assertInertia(fn (Assert $p) => $p
            ->where('diagnoses.0.label', 'Claude')->where('diagnoses.0.user', 'Sam')->where('open', $diagnosis->id));
    }

    public function test_chatgpt_gets_the_calls_details_and_answers(): void
    {
        Sleep::fake(); // the 429 below is retried
        Storage::fake('local');
        Settings::put(['ai.openai_key' => self::OPENAI_KEY, 'ai.openai_model' => 'gpt-5']);
        Storage::disk('local')->put('pcaps/test.pcap', $this->pcap([['198.51.100.7', '203.0.113.9', 5060, 5080,
            "INVITE sip:442079460000@203.0.113.9 SIP/2.0\r\nCall-ID: abc\r\n\r\nc=IN IP4 10.0.0.5\r\n"]]));
        $cdr = $this->cdr(['pcap_path' => 'pcaps/test.pcap']);
        $cdr->forceFill(['media' => ['rtp_audio_in_media_packet_count' => '0', 'rtp_audio_out_media_packet_count' => '2950',
            'remote_sdp' => "v=0\nc=IN IP4 10.0.0.5\n"]])->save();
        $diagnosis = AiDiagnosis::query()->create(['cdr_id' => $cdr->id, 'provider' => 'openai', 'model' => 'gpt-5', 'status' => 'thinking',
            'messages' => [['role' => 'user', 'content' => 'No audio for the caller.', 'at' => now()->toIso8601String()]]]);
        $quota = Http::response(['error' => ['message' => 'You exceeded your current quota']], 429);
        Http::fake(['api.openai.com/*' => Http::sequence()->push(['model' => 'gpt-5', 'status' => 'completed',
            'output' => [['type' => 'reasoning'], ['type' => 'message', 'content' => [['type' => 'output_text', 'text' => "## Summary\nThe customer's SDP has a private address."]]]],
            'usage' => ['input_tokens' => 3000, 'output_tokens' => 400]])
            // The second time: rate limited, and still after both retries.
            ->pushResponse($quota)->pushResponse($quota)->pushResponse($quota)]);

        (new RunAiDiagnosis($diagnosis->id))->handle();

        $diagnosis->refresh();
        $this->assertSame('done', $diagnosis->status);
        $this->assertSame("## Summary\nThe customer's SDP has a private address.", $diagnosis->messages[1]['content']);
        $this->assertSame(['input' => 3000, 'output' => 400], $diagnosis->usage);
        Http::assertSent(function (HttpRequest $r) {
            $first = $r['input'][0]['content'];

            return str_contains($r['instructions'], 'class 4 (wholesale carrier) softswitch')
                && str_contains($first, 'No audio for the caller.')
                && str_contains($first, 'rtp_audio_in_media_packet_count: 0')
                && str_contains($first, 'Acme (ACME)')
                && str_contains($first, 'INVITE sip:442079460000@203.0.113.9 SIP/2.0')
                && str_contains($first, 'c=IN IP4 10.0.0.5');
        });

        // A provider error is shown, worded for the admin.
        $diagnosis->forceFill(['status' => 'thinking'])->save();
        (new RunAiDiagnosis($diagnosis->id))->handle();
        $this->assertSame('failed', $diagnosis->fresh()->status);
        $this->assertStringContainsString('quota', $diagnosis->fresh()->error);
    }

    public function test_claude_is_asked_through_the_sdk(): void
    {
        Settings::put(['ai.anthropic_key' => self::CLAUDE_KEY]);
        $cdr = $this->cdr();
        $diagnosis = AiDiagnosis::query()->create(['cdr_id' => $cdr->id, 'provider' => 'anthropic', 'model' => 'claude-opus-5-5', 'status' => 'thinking',
            'messages' => [['role' => 'user', 'content' => 'One-way audio.', 'at' => now()->toIso8601String()]]]);
        ClaudeClient::$transporter = $network = new class implements ClientInterface
        {
            /** @var list<RequestInterface> */
            public array $requests = [];

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->requests[] = $request;

                return new PsrResponse(200, ['Content-Type' => 'application/json'], (string) json_encode([
                    'id' => 'msg_01', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
                    'content' => [['type' => 'thinking', 'thinking' => '', 'signature' => 'sig'], ['type' => 'text', 'text' => 'The carrier never sent RTP.']],
                    'stop_reason' => 'end_turn', 'stop_sequence' => null,
                    'usage' => ['input_tokens' => 1500, 'output_tokens' => 250, 'cache_read_input_tokens' => 500, 'cache_creation_input_tokens' => 0],
                ]));
            }
        };

        (new RunAiDiagnosis($diagnosis->id))->handle();

        $diagnosis->refresh();
        $this->assertSame('done', $diagnosis->status, (string) $diagnosis->error);
        $this->assertSame('The carrier never sent RTP.', $diagnosis->messages[1]['content']);
        $this->assertSame(['input' => 2000, 'output' => 250], $diagnosis->usage);

        $request = $network->requests[0];
        $body = json_decode((string) $request->getBody(), true);
        // SDK 1.x sends the API key as a bearer token.
        $this->assertSame('Bearer '.self::CLAUDE_KEY, $request->getHeaderLine('Authorization'));
        $this->assertStringContainsString('server-side-fallback-2026-07-01', $request->getHeaderLine('anthropic-beta'));
        $this->assertSame(['claude-opus-5-5', ['type' => 'adaptive'], ['effort' => 'high'], 'default', 16000],
            [$body['model'], $body['thinking'], $body['output_config'], $body['fallbacks'], $body['max_tokens']]);
        $this->assertSame(['type' => 'ephemeral'], $body['system'][0]['cache_control']);
        $this->assertStringContainsString('One-way audio.', $body['messages'][0]['content']);
    }
}
