<?php

namespace App\Services\Ai;

/**
 * Reads a call's per-call PCAP (Settings → Call captures: SIP only, no RTP)
 * back into its SIP messages, in order, as text: time, from → to, transport,
 * then the message with its SDP. What the AI diagnosis reads instead of the
 * binary file. IPv4 fragments (large INVITEs) are put back together; TLS
 * (5061) can't be read and is left out.
 */
final class SipMessages
{
    /** @return list<array{time: float, from: string, to: string, transport: string, text: string}> */
    public static function read(string $pcap): array
    {
        $h = fopen('php://memory', 'r+');
        fwrite($h, $pcap);
        rewind($h);
        try {
            return self::scan($h);
        } finally {
            fclose($h);
        }
    }

    /**
     * A capture file read one packet at a time (raw captures can be large):
     * the SIP messages between $from and $to (Unix seconds) that $keep
     * accepts, at most the latest $limit.
     *
     * @param  resource  $h
     * @param  (callable(array): bool)|null  $keep
     * @return list<array{time: float, from: string, to: string, transport: string, text: string}>
     */
    public static function scan($h, float $from = 0, float $to = INF, ?callable $keep = null, int $limit = PHP_INT_MAX): array
    {
        $global = fread($h, 24);
        if ($global === false || strlen($global) < 24) {
            return [];
        }
        $magic = bin2hex(substr($global, 0, 4));
        $le = in_array($magic, ['d4c3b2a1', '4d3cb2a1'], true);
        if (! $le && ! in_array($magic, ['a1b2c3d4', 'a1b23c4d'], true)) {
            return [];
        }
        $nano = in_array($magic, ['4d3cb2a1', 'a1b23c4d'], true);
        $u32 = $le ? 'V' : 'N';
        $link = unpack($u32, substr($global, 20, 4))[1] & 0x0FFFFFFF;
        $ipOffset = match ($link) {
            276 => 20, 113 => 16, 1 => 14, 0 => 4, 101, 228 => 0,
            default => null,
        };
        if ($ipOffset === null) {
            return [];
        }

        $out = [];
        $fragments = []; // key => ['time', 'parts' => offset => bytes, 'last' => bool]
        while (($rh = fread($h, 16)) !== false && strlen($rh) === 16) {
            ['ts' => $ts, 'sub' => $sub, 'incl' => $incl] = unpack("{$u32}ts/{$u32}sub/{$u32}incl", $rh);
            if ($incl > 262144) {
                break; // corrupt
            }
            $data = $incl > 0 ? fread($h, $incl) : '';
            if ($data === false || strlen($data) !== $incl) {
                break; // a file still being written: stop at its end
            }
            $time = $ts + $sub / ($nano ? 1e9 : 1e6);
            if ($time < $from || $time > $to) {
                continue;
            }
            $before = count($out);
            self::packet($out, $fragments, substr($data, $ipOffset), $time);
            if (count($out) > $before && $keep !== null && ! $keep($out[count($out) - 1])) {
                array_pop($out);
            }
            if (count($out) > 2 * $limit) {
                $out = array_slice($out, -$limit);
            }
        }
        usort($out, fn ($a, $b) => $a['time'] <=> $b['time']);

        return array_slice($out, -min($limit, max(1, count($out))));
    }

    private static function packet(array &$out, array &$fragments, string $packet, float $time): void
    {
        $version = strlen($packet) > 0 ? ord($packet[0]) >> 4 : 0;
        if ($version === 4 && strlen($packet) >= 20) {
            $ihl = (ord($packet[0]) & 0x0F) * 4;
            $total = unpack('n', substr($packet, 2, 2))[1];
            $id = unpack('n', substr($packet, 4, 2))[1];
            $frag = unpack('n', substr($packet, 6, 2))[1];
            $proto = ord($packet[9]);
            $src = inet_ntop(substr($packet, 12, 4)) ?: '?';
            $dst = inet_ntop(substr($packet, 16, 4)) ?: '?';
            $payload = substr($packet, $ihl, max(0, min($total, strlen($packet)) - $ihl));
            $more = ($frag & 0x2000) !== 0;
            $offset = ($frag & 0x1FFF) * 8;
            if ($more || $offset > 0) {
                $key = "{$src}|{$dst}|{$id}|{$proto}";
                $fragments[$key] ??= ['time' => $time, 'parts' => [], 'last' => false];
                $fragments[$key]['parts'][$offset] = $payload;
                $fragments[$key]['last'] = $fragments[$key]['last'] || ! $more;
                if ($whole = self::reassemble($fragments[$key])) {
                    self::transport($out, $fragments[$key]['time'], $src, $dst, $proto, $whole);
                    unset($fragments[$key]);
                }
                if (count($fragments) > 1000) {
                    $fragments = array_slice($fragments, -500, null, true); // pieces that never completed
                }

                return;
            }
            self::transport($out, $time, $src, $dst, $proto, $payload);
        } elseif ($version === 6 && strlen($packet) >= 40) {
            self::transport($out, $time, '['.(inet_ntop(substr($packet, 8, 16)) ?: '?').']', '['.(inet_ntop(substr($packet, 24, 16)) ?: '?').']',
                ord($packet[6]), substr($packet, 40));
        }
    }

    /** The messages as one text, for the AI: a header line per message, then the message itself. */
    public static function text(array $messages, int $maxBytes = 200_000): string
    {
        $text = '';
        foreach ($messages as $i => $m) {
            $entry = sprintf("--- %s  %s -> %s  (%s)\n%s\n\n", gmdate('H:i:s', (int) $m['time']).sprintf('.%03d', (int) (fmod($m['time'], 1) * 1000)),
                $m['from'], $m['to'], $m['transport'], rtrim($m['text']));
            if (strlen($text) + strlen($entry) > $maxBytes) {
                return $text.sprintf("[%d more SIP message(s) left out: the capture is longer than %d KB.]\n", count($messages) - $i, intdiv($maxBytes, 1000));
            }
            $text .= $entry;
        }

        return $text;
    }

    /** All of a fragmented datagram, once its last fragment and every piece before it are in. */
    private static function reassemble(array $f): ?string
    {
        if (! $f['last']) {
            return null;
        }
        ksort($f['parts']);
        $data = '';
        foreach ($f['parts'] as $offset => $part) {
            if ($offset !== strlen($data)) {
                return null; // a gap: still waiting
            }
            $data .= $part;
        }

        return $data;
    }

    private static function transport(array &$out, float $time, string $src, string $dst, int $proto, string $segment): void
    {
        if ($proto === 17 && strlen($segment) >= 8) { // UDP
            ['s' => $sport, 'd' => $dport] = unpack('ns/nd', substr($segment, 0, 4));
            self::sip($out, $time, "{$src}:{$sport}", "{$dst}:{$dport}", 'UDP', substr($segment, 8));
        } elseif ($proto === 6 && strlen($segment) >= 20) { // TCP
            ['s' => $sport, 'd' => $dport] = unpack('ns/nd', substr($segment, 0, 4));
            $headerLength = (ord($segment[12]) >> 4) * 4;
            self::sip($out, $time, "{$src}:{$sport}", "{$dst}:{$dport}", 'TCP', substr($segment, $headerLength));
        }
    }

    private static function sip(array &$out, float $time, string $from, string $to, string $transport, string $payload): void
    {
        // A request line ("INVITE sip:... SIP/2.0") or a status line ("SIP/2.0 200 OK"); keep-alives and TLS are skipped.
        if (! preg_match('#^(SIP/2\.0 \d{3}|[A-Z]+ \S+ SIP/2\.0)#', $payload)) {
            return;
        }
        $out[] = ['time' => $time, 'from' => $from, 'to' => $to, 'transport' => $transport,
            'text' => mb_convert_encoding(str_replace("\r\n", "\n", $payload), 'UTF-8', 'UTF-8')];
    }
}
