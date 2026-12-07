<?php

namespace App\Services\Freeswitch;

/**
 * The FreeSWITCH servers calls run on: this server's own, and the media nodes
 * (installer SS_MEDIA_NODES, more FreeSWITCH servers behind this server's
 * Kamailio). Each is reached over its event socket, with the same port and
 * password; a media node lets only this server in.
 *
 * Only the scheduler and queue worker use them (SELinux keeps PHP-FPM off the
 * network), and a media node that doesn't answer never stops this server's
 * own readings.
 */
class FreeswitchNodes
{
    /** This server's own FreeSWITCH. */
    public const MAIN = 'main';

    public function __construct(private EventSocket $main) {}

    /** @return list<string> the media nodes' addresses */
    public static function media(): array
    {
        return config('softswitch.media_nodes', []);
    }

    /** @return array<string, EventSocket> name ("main", or a media node's address) => its event socket */
    public function all(): array
    {
        $nodes = [self::MAIN => $this->main];
        foreach (self::media() as $ip) {
            $nodes[$ip] = $this->socket($ip);
        }

        return $nodes;
    }

    /** A media node's event socket (short timeouts: it is across the network). */
    public function socket(string $ip): EventSocket
    {
        return new EventSocket($ip, (int) config('softswitch.esl.port'), config('softswitch.esl.password'), 2.0);
    }
}
