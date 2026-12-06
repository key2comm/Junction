<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

/**
 * Settings → Alert channels: where alerts are posted besides the email.
 * App\Services\AlertNotifier formats and sends them.
 */
#[Hidden(['url', 'secret'])]
#[Fillable(['name', 'type', 'url', 'secret', 'enabled', 'min_severity', 'notify_resolved', 'status'])]
class AlertChannel extends Model
{
    public const TYPES = ['slack' => 'Slack', 'teams' => 'Microsoft Teams', 'webhook' => 'Webhook (JSON)'];

    public const SEVERITIES = ['warning' => 'All alerts', 'critical' => 'Critical alerts only'];

    protected function casts(): array
    {
        return [
            'url' => 'encrypted',
            'secret' => 'encrypted',
            'enabled' => 'boolean',
            'notify_resolved' => 'boolean',
            'status' => 'array',
        ];
    }

    /** Whether an alert of this severity goes to this channel. */
    public function wants(string $severity): bool
    {
        return $this->min_severity !== 'critical' || $severity === 'critical';
    }

    /** The address without its secret part, for the page: https://hooks.slack.com/…/AbCd */
    public function urlHint(): string
    {
        $parts = parse_url((string) $this->url);

        return ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '?').'/…'.substr((string) $this->url, -4);
    }
}
