<?php

namespace App\Services;

use Illuminate\Support\Str;

/**
 * Sends one SIP OPTIONS request over UDP and waits for the reply: is
 * something answering SIP there? SystemHealth uses it (from the scheduler: php-fpm
 * can't open network connections) to check that Kamailio, the SIP edge, is
 * answering on the carrier port. Kamailio answers OPTIONS addressed to itself.
 */
class SipProbe
{
    /** @return array{up: bool, code: ?int, ms: ?int, error: ?string} */
    public function options(string $host, int $port, float $timeout = 2.0): array
    {
        $target = str_contains($host, ':') ? "[{$host}]" : $host;
        $socket = @stream_socket_client("udp://{$target}:{$port}", $errno, $error, $timeout);
        if (! $socket) {
            return ['up' => false, 'code' => null, 'ms' => null, 'error' => $error ?: 'Could not open a UDP socket.'];
        }

        $local = (string) stream_socket_get_name($socket, false);
        $branch = 'z9hG4bK'.Str::random(16);
        $tag = Str::random(10);
        $callId = Str::uuid().'@junction-health';
        $request = "OPTIONS sip:{$target}:{$port} SIP/2.0\r\n"
            ."Via: SIP/2.0/UDP {$local};branch={$branch};rport\r\n"
            ."Max-Forwards: 2\r\n"
            ."From: <sip:health@{$target}>;tag={$tag}\r\n"
            ."To: <sip:{$target}:{$port}>\r\n"
            ."Call-ID: {$callId}\r\n"
            ."CSeq: 1 OPTIONS\r\n"
            ."User-Agent: Junction health check\r\n"
            ."Content-Length: 0\r\n\r\n";

        $started = microtime(true);
        stream_set_timeout($socket, (int) $timeout, (int) (($timeout - (int) $timeout) * 1_000_000));
        if (@fwrite($socket, $request) === false) {
            fclose($socket);

            return ['up' => false, 'code' => null, 'ms' => null, 'error' => 'Could not send the request.'];
        }
        $reply = @fread($socket, 4096);
        $timedOut = (bool) (stream_get_meta_data($socket)['timed_out'] ?? false);
        fclose($socket);

        if (! is_string($reply) || $reply === '' || $timedOut) {
            return ['up' => false, 'code' => null, 'ms' => null, 'error' => 'No reply to SIP OPTIONS within '.rtrim(rtrim(number_format($timeout, 1), '0'), '.').' s.'];
        }
        if (! preg_match('#^SIP/2\.0 (\d{3})#', $reply, $m) || ! str_contains($reply, $branch)) {
            return ['up' => false, 'code' => null, 'ms' => null, 'error' => 'The reply was not a SIP response to the check.'];
        }

        return ['up' => true, 'code' => (int) $m[1], 'ms' => (int) round((microtime(true) - $started) * 1000), 'error' => null];
    }
}
