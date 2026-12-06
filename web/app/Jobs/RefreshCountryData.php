<?php

namespace App\Jobs;

use App\Services\CountryRanges;
use App\Services\FirewallPolicy;
use App\Support\Settings;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Downloads the registries' country data again (weekly, or Settings →
 * Firewall → Download now). If countries are blocked, the firewall is
 * re-synced so it uses the new data. A failed download keeps the old data.
 */
class RefreshCountryData implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1200;

    public function handle(CountryRanges $ranges): void
    {
        $old = CountryRanges::meta();
        try {
            $new = $ranges->refresh();
            Settings::put([CountryRanges::META => $new]);
        } catch (Throwable $e) {
            Settings::put([CountryRanges::META => [...array_diff_key($old, ['downloading' => 1]),
                'error' => 'Downloading the country data failed: '.$e->getMessage(), 'error_at' => now()->toIso8601String()]]);
            report($e);

            return;
        }
        if (FirewallPolicy::countries()['mode'] !== 'off') {
            ApplyFirewallPolicy::dispatch();
        }
    }
}
