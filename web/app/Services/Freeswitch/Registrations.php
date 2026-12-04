<?php

namespace App\Services\Freeswitch;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use SimpleXMLElement;
use Throwable;

/**
 * Who is registered with the switch right now: the "internal" SIP profile,
 * where PBX phones and devices' SIP trunks (username & password) register.
 * Read from "sofia xmlstatus profile internal reg" ("show registrations" stays
 * empty: registrations aren't kept in FreeSWITCH's core database).
 *
 * php-fpm can't talk to FreeSWITCH (SELinux), so the scheduler reads them
 * every 15 seconds (refresh()) and the page only reads the cache (latest()).
 */
class Registrations
{
    public const PROFILE = 'internal';

    public const CACHE = 'softswitch.registrations';

    /** A reading older than this means the scheduler stopped: no status is shown. */
    public const STALE_SECONDS = 60;

    public function __construct(private EventSocket $esl) {}

    /** Scheduler: read FreeSWITCH now and cache it (null registrations: FreeSWITCH couldn't be asked). */
    public function refresh(): void
    {
        Cache::put(self::CACHE, ['at' => now()->toIso8601String(), 'users' => $this->byUsername()], now()->addMinutes(10));
    }

    /**
     * The latest reading, or null when there's none from the last minute.
     *
     * @return array{at: string, users: array<string, list<array<string, mixed>>>|null}|null
     */
    public static function latest(): ?array
    {
        $cached = Cache::get(self::CACHE);
        if (! is_array($cached) || ! isset($cached['at']) || CarbonImmutable::parse($cached['at'])->lt(now()->subSeconds(self::STALE_SECONDS))) {
            return null;
        }

        return $cached;
    }

    /**
     * Registrations by SIP username (lower case), or null when FreeSWITCH
     * can't be asked (not running, or the event socket is down).
     *
     * @return array<string, list<array{transport: ?string, ip: ?string, port: ?int, agent: ?string, reachable: ?bool}>>|null
     */
    public function byUsername(): ?array
    {
        try {
            $xml = $this->esl->api('sofia xmlstatus profile '.self::PROFILE.' reg', 3.0);
        } catch (Throwable) {
            return null;
        }

        return self::parse($xml);
    }

    /** @return array<string, list<array{transport: ?string, ip: ?string, port: ?int, agent: ?string, reachable: ?bool}>>|null */
    public static function parse(string $xml): ?array
    {
        $start = strpos($xml, '<profile');
        if ($start === false) {
            return null; // e.g. "Invalid Profile!": the profile isn't running
        }
        try {
            $doc = new SimpleXMLElement(substr($xml, $start), LIBXML_NONET);
        } catch (Throwable) {
            return null;
        }

        $out = [];
        foreach ($doc->registrations->registration ?? [] as $r) {
            $user = strtolower(trim((string) ($r->{'sip-auth-user'} ?? '')));
            if ($user === '') {
                continue;
            }
            // "Registered(UDP)(unknown) exp(...)", "Registered(WSS-NAT)..."
            preg_match('/^Registered\(([^)]+)\)/', (string) $r->status, $m);
            $ping = (string) ($r->{'ping-status'} ?? '');
            $out[$user][] = [
                'transport' => isset($m[1]) ? str_replace('-NAT', '', $m[1]) : null,
                'ip' => ((string) $r->{'network-ip'}) ?: null,
                'port' => ((int) $r->{'network-port'}) ?: null,
                'agent' => ((string) $r->agent) ?: null,
                // Only known when FreeSWITCH pings registrations (OPTIONS).
                'reachable' => $ping === '' ? null : $ping === 'Reachable',
            ];
        }

        return $out;
    }
}
