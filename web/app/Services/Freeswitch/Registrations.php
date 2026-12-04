<?php

namespace App\Services\Freeswitch;

use SimpleXMLElement;
use Throwable;

/**
 * Who is registered with the switch right now: the "internal" SIP profile,
 * where PBX phones and devices' SIP trunks (username & password) register.
 * Read from "sofia xmlstatus profile internal reg" ("show registrations" stays
 * empty: registrations aren't kept in FreeSWITCH's core database).
 */
class Registrations
{
    public const PROFILE = 'internal';

    public function __construct(private EventSocket $esl) {}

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
