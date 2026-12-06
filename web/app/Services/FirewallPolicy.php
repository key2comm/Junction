<?php

namespace App\Services;

use App\Jobs\ApplyFirewallPolicy;
use App\Models\FirewallEntry;
use App\Support\IpNet;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Settings -> Firewall state: the whitelist/blacklist (FirewallEntry), the
 * service lockdown (SSH, admin web login, PBX SIP) and the countries blocked
 * (or the only ones allowed), from App\Services\CountryRanges.
 *
 * Safety: a change that could lock people out (turning a lockdown on, or
 * removing a whitelist entry while one is on) is "pending" until an admin
 * confirms it. If nobody confirms within CONFIRM_SECONDS, the firewall helper
 * rolls the firewall back on its own and the app falls back to the saved
 * "fallback" lockdown (for whitelist removals: SSH/PBX lockdown off) and,
 * for a country change, the countries as they were ("fallback_countries").
 */
final class FirewallPolicy
{
    public const LOCKDOWN = 'firewall.lockdown';

    public const PENDING = 'firewall.pending';

    /** {mode: off|block|allow, codes: list<string>} */
    public const COUNTRIES = 'firewall.countries';

    public const COUNTRY_MODES = ['off' => 'Off', 'block' => 'Block these countries', 'allow' => 'Allow only these countries'];

    /** Last status from the helper (fail2ban bans, SSH clients). */
    public const STATUS = 'softswitch.firewall.status';

    /** Last error from a firewall job, shown on the page. */
    public const ERROR = 'softswitch.firewall.error';

    private const TRUSTED = 'softswitch.firewall.trusted';

    /**
     * Carriers' SIP trunk IPs (hostnames resolved by the queue worker in
     * FirewallSync::applyPolicy): trusted like the whitelist, every port (the
     * user's choice), and never banned by fail2ban.
     */
    public const CARRIER_TRUST = 'softswitch.firewall.carrier_trust';

    /** How long the admin has to confirm (the helper's timer gets the same, from when it applies). */
    public const CONFIRM_SECONDS = 180;

    /** After the deadline, wait this long for the helper's own rollback before re-syncing. */
    public const GRACE_SECONDS = 30;

    public const SERVICES = ['ssh' => 'SSH', 'web' => 'Admin web login', 'pbx' => 'PBX phones (SIP)'];

    /** @return array{ssh: bool, web: bool, pbx: bool} the lockdown in force (an unconfirmed change past its deadline doesn't count) */
    public static function lockdown(): array
    {
        $pending = Settings::get(self::PENDING);
        if (is_array($pending) && self::expired($pending)) {
            return self::flags($pending['fallback'] ?? []);
        }

        return self::flags(Settings::get(self::LOCKDOWN, []));
    }

    /** @return array{mode: string, codes: list<string>} the countries in force (an unconfirmed change past its deadline doesn't count) */
    public static function countries(): array
    {
        $pending = Settings::get(self::PENDING);
        if (is_array($pending) && self::expired($pending) && array_key_exists('fallback_countries', $pending)) {
            return self::countryValue($pending['fallback_countries']);
        }

        return self::countryValue(Settings::get(self::COUNTRIES));
    }

    /** Save countries that could cut someone off: applied with the helper's rollback timer, kept only if confirmed. */
    public static function beginCountries(array $countries, array $fallback, string $what): void
    {
        Settings::put([
            self::COUNTRIES => self::countryValue($countries),
            self::PENDING => [
                'until' => CarbonImmutable::now()->addSeconds(self::CONFIRM_SECONDS)->toIso8601String(),
                'what' => $what,
                'helper' => true,
                'fallback' => self::lockdown(),
                'fallback_countries' => self::countryValue($fallback),
            ],
        ]);
        Cache::forget(self::ERROR);
        ApplyFirewallPolicy::dispatch(confirm: true);
    }

    /** Save countries that can't lock anyone out (fewer blocked) and apply them. */
    public static function setCountries(array $countries): void
    {
        Settings::put([self::COUNTRIES => self::countryValue($countries)]);
        ApplyFirewallPolicy::dispatch();
    }

    /** Put back what a pending change replaced (its lockdown, and its countries if it changed them). */
    public static function restoreFallback(array $pending): void
    {
        $values = [self::LOCKDOWN => self::flags($pending['fallback'] ?? []), self::PENDING => null];
        if (array_key_exists('fallback_countries', $pending)) {
            $values[self::COUNTRIES] = self::countryValue($pending['fallback_countries']);
        }
        Settings::put($values);
    }

    /** @return array{until: string, what: string, helper: bool, fallback: array}|null a change waiting for confirmation */
    public static function pending(): ?array
    {
        $pending = Settings::get(self::PENDING);

        return is_array($pending) && ! self::expired($pending) ? $pending : null;
    }

    /**
     * Save a lockdown that needs confirming. $helper: the firewall itself
     * changes (SSH/PBX), so it is applied with the helper's rollback timer.
     */
    public static function begin(array $lockdown, array $fallback, string $what, bool $helper): void
    {
        Settings::put([
            self::LOCKDOWN => self::flags($lockdown),
            self::PENDING => [
                'until' => CarbonImmutable::now()->addSeconds(self::CONFIRM_SECONDS)->toIso8601String(),
                'what' => $what,
                'helper' => $helper,
                'fallback' => self::flags($fallback),
            ],
        ]);
        Cache::forget(self::ERROR);
        if ($helper) {
            ApplyFirewallPolicy::dispatch(confirm: true);
        }
    }

    /** Save a lockdown that can't lock anyone out (turning things off) and apply it. */
    public static function set(array $lockdown): void
    {
        Settings::put([self::LOCKDOWN => self::flags($lockdown)]);
        ApplyFirewallPolicy::dispatch();
    }

    /** The admin confirmed the pending change. Returns false if there was none (or it timed out). */
    public static function confirm(): bool
    {
        $pending = self::pending();
        if ($pending === null) {
            return false;
        }
        Settings::put([self::PENDING => null]);
        if ($pending['helper'] ?? false) {
            \App\Jobs\ConfirmFirewallPolicy::dispatch($pending['fallback'], $pending['fallback_countries'] ?? null);
        }

        return true;
    }

    /**
     * Undo a pending change: the saved fallback lockdown is restored and the
     * firewall re-synced (after the helper's rollback, if it hasn't run yet).
     * $force: now, not only once the deadline has passed.
     */
    public static function finalizeExpired(bool $force = false): bool
    {
        $pending = Settings::get(self::PENDING);
        if (! is_array($pending)) {
            return false;
        }
        $past = CarbonImmutable::parse($pending['until'])->addSeconds(self::GRACE_SECONDS)->isPast();
        if (! $force && ! $past) {
            return false;
        }
        self::restoreFallback($pending);
        Cache::put(self::ERROR, "The firewall change \"{$pending['what']}\" wasn't confirmed in time, so it was undone.", now()->addDay());
        ApplyFirewallPolicy::dispatch(rollbackFirst: (bool) ($pending['helper'] ?? false));

        return true;
    }

    /** @return list<string> whitelisted IPs/networks (hostnames as resolved at the last sync) */
    public static function trustedNets(): array
    {
        return Cache::remember(self::TRUSTED, 300, fn () => FirewallEntry::query()->where('list', 'allow')->orderBy('id')->get()
            ->flatMap(fn (FirewallEntry $e) => $e->nets())
            ->merge(Cache::get(self::CARRIER_TRUST, []))
            ->unique()->values()->all());
    }

    /** @return list<string> */
    public static function blockedNets(): array
    {
        return FirewallEntry::query()->where('list', 'block')->active()->orderBy('id')->get()
            ->flatMap(fn (FirewallEntry $e) => $e->nets())->unique()->values()->all();
    }

    public static function forgetTrusted(): void
    {
        Cache::forget(self::TRUSTED);
    }

    public static function isTrusted(?string $ip): bool
    {
        if ($ip === null) {
            return false;
        }
        if (in_array($ip, ['127.0.0.1', '::1'], true)) {
            return true;
        }

        return IpNet::inAny($ip, self::trustedNets());
    }

    /** Input for "softswitch-firewall policy". */
    public static function helperInput(): string
    {
        $lines = [];
        foreach (self::trustedNets() as $net) {
            $lines[] = 'trust '.$net;
        }
        foreach (self::blockedNets() as $net) {
            $lines[] = 'block '.$net;
        }
        foreach (['ssh', 'pbx'] as $service) {
            if (self::lockdown()[$service]) {
                $lines[] = 'lock '.$service;
            }
        }
        // Countries: "geo-mode block|allow", then "geo <network>" lines (the whitelist, carriers,
        // private networks and replies to the switch's own connections are never affected).
        $countries = self::countries();
        if ($countries['mode'] !== 'off' && $countries['codes'] !== []) {
            $lines[] = 'geo-mode '.$countries['mode'];
            foreach (app(CountryRanges::class)->networks($countries['codes']) as $net) {
                $lines[] = 'geo '.$net;
            }
        }

        return implode("\n", $lines)."\n";
    }

    /** @return array{ssh: bool, web: bool, pbx: bool} */
    private static function flags(mixed $value): array
    {
        $value = is_array($value) ? $value : [];

        return ['ssh' => (bool) ($value['ssh'] ?? false), 'web' => (bool) ($value['web'] ?? false), 'pbx' => (bool) ($value['pbx'] ?? false)];
    }

    /** @return array{mode: string, codes: list<string>} */
    public static function countryValue(mixed $value): array
    {
        $value = is_array($value) ? $value : [];
        $mode = isset(self::COUNTRY_MODES[$value['mode'] ?? '']) ? $value['mode'] : 'off';
        $codes = array_values(array_unique(array_filter((array) ($value['codes'] ?? []), fn ($c) => is_string($c) && preg_match('/^[A-Z]{2}$/', $c))));
        sort($codes);

        return ['mode' => $codes === [] ? 'off' : $mode, 'codes' => $codes];
    }

    private static function expired(array $pending): bool
    {
        return ! isset($pending['until']) || CarbonImmutable::parse($pending['until'])->isPast();
    }
}
