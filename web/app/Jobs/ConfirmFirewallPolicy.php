<?php

namespace App\Jobs;

use App\Services\FirewallPolicy;
use App\Services\FirewallSync;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * The admin kept a pending firewall change: tell the helper to save it. If the
 * helper had already rolled it back (too late), fall back and re-sync.
 */
class ConfirmFirewallPolicy implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /**
     * @param  array{ssh: bool, web: bool, pbx: bool}  $fallback
     * @param  array{mode: string, codes: list<string>}|null  $fallbackCountries  set when the change was to the countries
     */
    public function __construct(public array $fallback, public ?array $fallbackCountries = null) {}

    public function handle(FirewallSync $firewall): void
    {
        if ($firewall->confirm()) {
            return;
        }
        FirewallPolicy::restoreFallback(['fallback' => $this->fallback]
            + ($this->fallbackCountries !== null ? ['fallback_countries' => $this->fallbackCountries] : []));
        Cache::put(FirewallPolicy::ERROR, 'The confirmation arrived after the firewall had already undone the change. Please make it again.', now()->addDay());
        $firewall->applyPolicy();
    }
}
