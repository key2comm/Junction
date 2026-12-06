<?php

namespace App\Services;

use App\Jobs\SendAlertNotification;
use App\Models\Alert;
use App\Models\AlertChannel;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Posts alerts to the channels in Settings → Alert channels (Slack, Microsoft
 * Teams or any webhook), when they open and, if the channel wants it, when
 * they resolve. Sending happens on the queue, so a slow or broken channel
 * never holds up the alert check; "Background jobs stuck" is posted straight
 * away instead, as the queue can't deliver it. php-fpm can't reach the
 * network (SELinux), so nothing here runs in a web request.
 *
 * Webhook requests are signed: X-Junction-Signature is
 * "sha256=" . hex HMAC-SHA256 of "{X-Junction-Timestamp}.{body}" with the
 * channel's secret.
 */
class AlertNotifier
{
    /** Alert types posted straight away rather than through the queue. */
    private const IMMEDIATE = ['queue_stuck'];

    private const MAX_DETAILS = 8;

    /** Send an alert's news (opened or resolved) to the channels that want it. */
    public static function dispatch(Alert $alert, string $event, bool $fromWeb = false): void
    {
        if (! AlertChannel::query()->where('enabled', true)->exists()) {
            return;
        }
        if (! $fromWeb && in_array($alert->type, self::IMMEDIATE, true)) {
            app(self::class)->send($alert, $event);

            return;
        }
        SendAlertNotification::dispatch($alert->id, $event);
    }

    public function send(Alert $alert, string $event): void
    {
        $alert->loadMissing(['account', 'trunk', 'gateway']);
        foreach (AlertChannel::query()->where('enabled', true)->orderBy('id')->get() as $channel) {
            if (! $channel->wants($alert->severity) || ($event === 'resolved' && ! $channel->notify_resolved)) {
                continue;
            }
            $this->deliver($channel, $alert, $event);
        }
    }

    /** Settings → Alert channels → Test: a sample alert. */
    public function test(AlertChannel $channel): array
    {
        $alert = new Alert(['type' => 'test', 'severity' => 'warning', 'status' => 'open',
            'title' => "Test from Junction: alerts will be posted here ({$channel->name}).", 'details' => ['channel' => $channel->name]]);
        $alert->opened_at = now();

        return $this->deliver($channel, $alert, 'test');
    }

    /** POST one alert to one channel; the result is saved as the channel's status. */
    public function deliver(AlertChannel $channel, Alert $alert, string $event): array
    {
        $body = json_encode($this->payload($channel->type, $alert, $event), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $headers = ['User-Agent' => 'Junction'];
        if ($channel->type === 'webhook') {
            $ts = (string) time();
            $headers += ['X-Junction-Event' => "alert.{$event}", 'X-Junction-Timestamp' => $ts];
            if ($channel->secret) {
                $headers['X-Junction-Signature'] = 'sha256='.hash_hmac('sha256', "{$ts}.{$body}", $channel->secret);
            }
        }

        try {
            // No redirects, and the reply's body is never shown: only its status.
            $r = Http::withHeaders($headers)->withOptions(['allow_redirects' => false])->connectTimeout(5)->timeout(10)
                ->withBody($body, 'application/json')->post($channel->url);
            $status = $r->successful()
                ? ['ok' => true, 'message' => $event === 'test' ? 'Test message delivered.' : 'Delivered.']
                : ['ok' => false, 'message' => "Refused with HTTP {$r->status()}.".($r->status() === 404 || $r->status() === 410 ? ' The webhook address may have been deleted.' : '')];
        } catch (ConnectionException) {
            $status = ['ok' => false, 'message' => 'Could not connect to '.(parse_url((string) $channel->url, PHP_URL_HOST) ?: 'the address').'.'];
        } catch (Throwable $e) {
            Log::warning('Alert channel failed', ['channel' => $channel->id, 'error' => $e->getMessage()]);
            $status = ['ok' => false, 'message' => 'Sending failed: '.class_basename($e).'.'];
        }
        $status['at'] = now()->toIso8601String();
        $channel->update(['status' => $status]);

        return $status;
    }

    /** The request body for a channel type. */
    public function payload(string $type, Alert $alert, string $event): array
    {
        $label = $alert->type === 'test' ? 'Test alert' : (AlertEngine::RULES[$alert->type]['label'] ?? $alert->type);
        $resolved = $event === 'resolved';
        $heading = $resolved ? "Resolved: {$label}" : '['.strtoupper($alert->severity)."] {$label}";
        $url = route('alerts.index');
        $facts = $this->facts($alert);

        return match ($type) {
            'slack' => ['text' => implode("\n", array_filter([
                ($resolved ? ':white_check_mark:' : ($alert->severity === 'critical' ? ':red_circle:' : ':large_orange_circle:'))
                    .' *'.$this->slack($heading).'*',
                $this->slack((string) $alert->title),
                $alert->action_taken ? '*Action taken:* '.$this->slack($alert->action_taken) : null,
                ...array_map(fn ($k, $v) => '• '.$this->slack($k).': '.$this->slack($v), array_keys($facts), $facts),
                "<{$url}|Open alerts>",
            ]))],
            'teams' => ['type' => 'message', 'attachments' => [[
                'contentType' => 'application/vnd.microsoft.card.adaptive',
                'contentUrl' => null,
                'content' => [
                    '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
                    'type' => 'AdaptiveCard',
                    'version' => '1.4',
                    'body' => array_values(array_filter([
                        ['type' => 'TextBlock', 'text' => $heading, 'weight' => 'Bolder', 'size' => 'Medium', 'wrap' => true,
                            'color' => $resolved ? 'Good' : ($alert->severity === 'critical' ? 'Attention' : 'Warning')],
                        ['type' => 'TextBlock', 'text' => (string) $alert->title, 'wrap' => true],
                        $alert->action_taken ? ['type' => 'TextBlock', 'text' => "Action taken: {$alert->action_taken}", 'wrap' => true, 'weight' => 'Bolder'] : null,
                        $facts ? ['type' => 'FactSet', 'facts' => array_map(fn ($k, $v) => ['title' => $k, 'value' => $v], array_keys($facts), $facts)] : null,
                    ])),
                    'actions' => [['type' => 'Action.OpenUrl', 'title' => 'Open alerts', 'url' => $url]],
                ],
            ]]],
            default => [
                'event' => "alert.{$event}",
                'sent_at' => now()->toIso8601String(),
                'alert' => [
                    'id' => $alert->id,
                    'type' => $alert->type,
                    'label' => $label,
                    'kind' => AlertEngine::RULES[$alert->type]['kind'] ?? null,
                    'severity' => $alert->severity,
                    'status' => $alert->status,
                    'title' => $alert->title,
                    'details' => $alert->details,
                    'action_taken' => $alert->action_taken,
                    'account' => $alert->account?->only(['id', 'code', 'name']),
                    'trunk' => $alert->trunk?->only(['id', 'name']),
                    'gateway' => $alert->gateway?->only(['id', 'name']),
                    'opened_at' => $alert->opened_at?->toIso8601String(),
                    'resolved_at' => $alert->resolved_at?->toIso8601String(),
                    'url' => $url,
                ],
            ],
        };
    }

    /** @return array<string, string> the alert's details, readable and short */
    private function facts(Alert $alert): array
    {
        $facts = [];
        foreach (array_slice((array) $alert->details, 0, self::MAX_DETAILS, true) as $key => $value) {
            $text = is_array($value)
                ? implode(', ', array_map(fn ($v) => is_scalar($v) ? (string) $v : json_encode($v), $value))
                : (is_bool($value) ? ($value ? 'yes' : 'no') : (string) $value);
            $facts[ucfirst(str_replace('_', ' ', (string) $key))] = Str::limit($text, 200);
        }

        return $facts;
    }

    /** Slack mrkdwn: &, < and > must be escaped. */
    private function slack(string $text): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);
    }
}
