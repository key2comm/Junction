<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Jobs\TestAlertChannel;
use App\Models\AlertChannel;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings → Alert channels: post alerts to Slack, Microsoft Teams or any
 * webhook, besides the email. The webhook address is write-only (it is the
 * password to the channel): stored encrypted, only its host and last 4
 * characters shown. Saving one sends a test message from the queue.
 */
class AlertChannelController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('settings/AlertChannels', [
            'channels' => AlertChannel::query()->orderBy('name')->get()->map(fn (AlertChannel $c) => [
                ...$c->only(['id', 'name', 'type', 'enabled', 'min_severity', 'notify_resolved', 'status']),
                'url_hint' => $c->urlHint(),
                'secret' => $c->type === 'webhook' ? $c->secret : null,
            ]),
            'types' => AlertChannel::TYPES,
            'severities' => AlertChannel::SEVERITIES,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request, null);
        $channel = AlertChannel::create([...$data, 'secret' => $data['type'] === 'webhook' ? Str::random(40) : null]);
        $this->test($channel, "Channel {$channel->name} added. Sending a test message…");

        return to_route('alert-channels.index');
    }

    public function update(Request $request, AlertChannel $alertChannel): RedirectResponse
    {
        $data = $this->validated($request, $alertChannel);
        if (($data['url'] ?? '') === '') {
            unset($data['url']);
        }
        if ($request->boolean('new_secret') && $alertChannel->type === 'webhook') {
            $data['secret'] = Str::random(40);
        }
        $alertChannel->update($data);
        $this->test($alertChannel, "Channel {$alertChannel->name} saved. Sending a test message…");

        return to_route('alert-channels.index');
    }

    public function sendTest(AlertChannel $alertChannel): RedirectResponse
    {
        $this->test($alertChannel, null);

        return to_route('alert-channels.index');
    }

    public function destroy(AlertChannel $alertChannel): RedirectResponse
    {
        $alertChannel->delete();
        Inertia::flash('toast', ['type' => 'success', 'message' => "Channel {$alertChannel->name} removed."]);

        return to_route('alert-channels.index');
    }

    private function test(AlertChannel $channel, ?string $toast): void
    {
        $channel->update(['status' => ['checking' => true, 'at' => now()->toIso8601String()]]);
        TestAlertChannel::dispatch($channel->id);
        if ($toast) {
            Inertia::flash('toast', ['type' => 'success', 'message' => $toast]);
        }
    }

    private function validated(Request $request, ?AlertChannel $channel): array
    {
        $request->merge(['url' => trim((string) $request->input('url')), 'name' => trim((string) $request->input('name'))]);
        $type = $channel?->type ?? $request->input('type');

        return $request->validate([
            'name' => ['required', 'string', 'max:64'],
            'type' => $channel ? ['prohibited'] : ['required', Rule::in(array_keys(AlertChannel::TYPES))],
            'url' => [$channel ? 'nullable' : 'required', 'string', 'max:1000', 'url:https,http', $this->urlRule((string) $type)],
            'enabled' => ['boolean'],
            'min_severity' => ['required', Rule::in(array_keys(AlertChannel::SEVERITIES))],
            'notify_resolved' => ['boolean'],
        ], [
            'url.required' => 'Paste the webhook address.',
            'url.url' => "That isn't a web address (it starts with https://).",
            'type.prohibited' => "A channel's type can't be changed: add a new channel instead.",
        ]);
    }

    /** Slack and Teams addresses are https; Slack's are on hooks.slack.com. Nothing on this server or its cloud metadata. */
    private function urlRule(string $type): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($type) {
            $parts = parse_url((string) $value) ?: [];
            $scheme = strtolower($parts['scheme'] ?? '');
            $host = strtolower(trim($parts['host'] ?? '', '[]'));
            if (in_array($type, ['slack', 'teams'], true) && $scheme !== 'https') {
                $fail('The address must start with https://.');
            } elseif ($type === 'slack' && $host !== 'hooks.slack.com') {
                $fail('A Slack webhook address starts with https://hooks.slack.com/.');
            } elseif (isset($parts['user']) || isset($parts['pass'])) {
                $fail("The address can't contain a login; for a webhook, check the signature instead.");
            } elseif ($host === 'localhost' || str_ends_with($host, '.localhost') || self::internalIp($host)) {
                $fail("The address can't be this server or a link-local address.");
            }
        };
    }

    private static function internalIp(string $host): bool
    {
        if (! filter_var($host, FILTER_VALIDATE_IP)) {
            return false;
        }

        // Loopback, link-local (cloud metadata), unspecified.
        return (bool) preg_match('/^(127\.|169\.254\.|0\.|::1$|::$|fe80:|::ffff:127\.|::ffff:169\.254\.)/i', $host);
    }
}
