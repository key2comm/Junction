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
        if (strlen($pcap) < 24) {
            return [];
        }
        $magic = bin2hex(substr($pcap, 0, 4));
        $le = in_array($magic, ['d4c3b2a1', '4d3cb2a1'], true);
        if (! $le && ! in_array($magic, ['a1b2c3d4', 'a1b23c4d'], true)) {
            return [];
        }
        $nano = in_array($magic, ['4d3cb2a1', 'a1b23c4d'], true);
        $u32 = $le ? 'V' : 'N';
        $link = unpack($u32, substr($pcap, 20, 4))[1] & 0x0FFFFFFF;
        $ipOffset = match ($link) {
            276 => 20, 113 => 16, 1 => 14, 0 => 4, 101, 228 => 0,
            default => null,
        };
        if ($ipOffset === null) {
            return [];
        }

        $out = [];
        $fragments = []; // key => ['time' => float, 'header' => ip header info, 'parts' => offset => bytes, 'last' => bool]
        $pos = 24;
        $size = strlen($pcap);
        while ($pos + 16 <= $size) {
            ['ts' => $ts, 'sub' => $sub, 'incl' => $incl] = unpack("{$u32}ts/{$u32}sub/{$u32}incl", substr($pcap, $pos, 12));
            $pos += 16;
            if ($incl > 262144 || $pos + $incl > $size) {
                break;
            }
            $packet = substr($pcap, $pos + $ipOffset, $incl - $ipOffset);
            $pos += $incl;
            $time = $ts + $sub / ($nano ? 1e9 : 1e6);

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
                    $fragments[$key] ??= ['time' => $time, 'src' => $src, 'dst' => $dst, 'proto' => $proto, 'parts' => [], 'last' => false];
                    $fragments[$key]['parts'][$offset] = $payload;
                    $fragments[$key]['last'] = $fragments[$key]['last'] || ! $more;
                    if ($whole = self::reassemble($fragments[$key])) {
                        self::transport($out, $fragments[$key]['time'], $src, $dst, $proto, $whole);
                        unset($fragments[$key]);
                    }

                    continue;
                }
                self::transport($out, $time, $src, $dst, $proto, $payload);
            } elseif ($version === 6 && strlen($packet) >= 40) {
                self::transport($out, $time, '['.(inet_ntop(substr($packet, 8, 16)) ?: '?').']', '['.(inet_ntop(substr($packet, 24, 16)) ?: '?').']',
                    ord($packet[6]), substr($packet, 40));
            }
        }
        usort($out, fn ($a, $b) => $a['time'] <=> $b['time']);

        return $out;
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
