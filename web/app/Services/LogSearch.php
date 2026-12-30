<?php

namespace App\Services;

use App\Models\Cdr;
use App\Services\Ai\SipMessages;
use App\Services\Router;
use App\Support\Captures;
use Carbon\CarbonImmutable;

/**
 * Settings → Logs: searches the raw SIP capture (every SIP message on the SIP
 * ports, including ones the firewall then drops: tcpdump sees packets before
 * it) and FreeSWITCH's own log. Run by a queued job (App\Jobs\SearchLogs):
 * php-fpm doesn't read these files (SELinux).
 */
final class LogSearch
{
    /** At most this many results are kept (the latest). */
    public const LIMIT = 500;

    /** At most this much of the end of freeswitch.log is read. */
    public const LOG_BYTES = 32 * 1024 * 1024;

    public function __construct(private ?string $rawDirectory = null, private ?string $logFile = null) {}

    /** @return array{messages: list<array>, files: int, captures: bool} */
    public function sip(string $query, int $minutes, ?CarbonImmutable $now = null): array
    {
        $to = ($now ?? CarbonImmutable::now())->getTimestamp();
        $from = $to - $minutes * 60;
        $files = [];
        foreach (glob(($this->rawDirectory ?? Captures::rawDirectory()).'/sip-*.pcap') ?: [] as $file) {
            // A file holds about 5 minutes from the time in its name.
            if (preg_match('/sip-(\d{14})\.pcap$/', $file, $m)
                && ($start = CarbonImmutable::createFromFormat('YmdHis', $m[1], 'UTC')->getTimestamp()) <= $to && $start + 2 * PcapExtractor::ROTATE_SECONDS >= $from) {
                $files[$start] = $file;
            }
        }
        ksort($files);

        $needle = mb_strtolower(trim($query));
        $keep = $needle === '' ? null : fn (array $m) => str_contains(mb_strtolower($m['from'].' '.$m['to'].' '.$m['text']), $needle);
        $messages = [];
        foreach ($files as $file) {
            $h = @fopen($file, 'rb');
            if ($h === false) {
                continue;
            }
            try {
                $messages = [...$messages, ...SipMessages::scan($h, $from, $to, $keep, self::LIMIT)];
            } finally {
                fclose($h);
            }
            if (count($messages) > 2 * self::LIMIT) {
                $messages = array_slice($messages, -self::LIMIT);
            }
        }
        usort($messages, fn ($a, $b) => $a['time'] <=> $b['time']);

        $messages = array_slice($messages, -self::LIMIT);
        $why = $this->whyRefused($messages);

        return [
            'messages' => array_map(fn ($m) => [...$m, 'summary' => strtok($m['text'], "\n") ?: '', 'why' => preg_match('#^SIP/2\\.0 [4-6]\\d\\d#', $m['text']) ? ($why[self::callId($m['text'])] ?? null) : null], $messages),
            'files' => count($files),
            'captures' => Captures::enabled(),
        ];
    }

    /** The Call-ID header of a SIP message, or null. */
    private static function callId(string $text): ?string
    {
        return preg_match('/^(?:Call-ID|i):[ \t]*(\S+)/mi', $text, $m) ? $m[1] : null;
    }

    /**
     * Why each refused call was refused, by Call-ID: for responses of 400 and up,
     * the call record's reason in plain words (what the switch decided), or, for
     * a call it sent on to carriers, what each carrier answered. A Call-ID with
     * no call record was refused before routing.
     *
     * @param  list<array>  $messages
     * @return array<string, string> Call-ID => explanation
     */
    private function whyRefused(array $messages): array
    {
        $ids = [];
        foreach ($messages as $m) {
            if (preg_match('#^SIP/2\.0 ([4-6]\d\d)#', $m['text'], $c) && ($id = self::callId($m['text']))) {
                $ids[$id] = (int) $c[1];
            }
        }
        if ($ids === []) {
            return [];
        }
        // A carrier leg's Call-ID is "<call uuid>-<n><hex>" (route.lua); the customer's own is the call's sip_call_id.
        $uuids = [];
        foreach (array_keys($ids) as $id) {
            $uuids[$id] = preg_match('/^([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})-\d/i', $id, $u) ? strtolower($u[1]) : null;
        }
        $first = min(array_column($messages, 'time')) - 3600;
        $cdrs = Cdr::query()->where('started_at', '>=', CarbonImmutable::createFromTimestampUTC((int) $first))
            ->where(fn ($q) => $q->whereIn('sip_call_id', array_keys($ids))->orWhereIn('uuid', array_filter(array_unique($uuids))))
            ->with(['customer:id,code', 'attemptLog' => fn ($q) => $q->orderBy('attempt'), 'attemptLog.trunk:id,name,account_id', 'attemptLog.trunk.account:id,code', 'attemptLog.gateway:id,name'])
            ->get();
        $byCallId = $cdrs->filter(fn ($c) => $c->sip_call_id !== null)->keyBy('sip_call_id');
        $byUuid = $cdrs->keyBy(fn ($c) => strtolower((string) $c->uuid));

        $out = [];
        foreach ($ids as $id => $code) {
            $cdr = $byCallId[$id] ?? ($uuids[$id] ? ($byUuid[$uuids[$id]] ?? null) : null);
            if (! $cdr) {
                $out[$id] = $code === 401 || $code === 407
                    ? null // the normal digest challenge: the next request carries the password
                    : "No call record has this Call-ID, so it was refused before routing: likely causes: the sender's address isn't allowed, its SIP password is wrong or missing, or its login isn't set up. Search the FreeSWITCH log for the sender's IP address for the reason.";

                continue;
            }
            $onCarrierLeg = $uuids[$id] !== null && ($byCallId[$id] ?? null) === null;
            $out[$id] = $onCarrierLeg ? $this->carrierWhy($cdr, $code) : $this->switchWhy($cdr, $code);
        }

        return array_filter($out);
    }

    /** What the switch decided about the customer's call. */
    private function switchWhy(Cdr $cdr, int $code): string
    {
        $reason = (string) $cdr->hangup_cause;
        $who = $cdr->customer ? " Customer {$cdr->customer->code}." : '';
        if (isset(Router::REASONS[$reason])) {
            return 'Refused by the switch ('.$reason.'): '.Router::REASONS[$reason].$who;
        }
        if ($cdr->attempts > 0) {
            return "The switch routed this call to {$cdr->attempts} carrier(s); the answer to the caller is the last carrier's.".$this->attempts($cdr).$who;
        }

        return "The switch ended this call with {$code}".($reason !== '' ? " ({$reason})" : '').'.'.$who;
    }

    /** A carrier's answer to a leg we sent it. */
    private function carrierWhy(Cdr $cdr, int $code): string
    {
        return "A carrier refused our call with {$code}: the switch sent this leg after routing the customer's call, and did not decide this itself.".$this->attempts($cdr);
    }

    private function attempts(Cdr $cdr): string
    {
        $lines = [];
        foreach ($cdr->attemptLog as $a) {
            $trunk = $a->trunk ? "{$a->trunk->account->code} / {$a->trunk->name}" : 'carrier';
            $lines[] = " #{$a->attempt} {$trunk}".($a->gateway ? " via {$a->gateway->name}" : '').': '.($a->answered_at ? 'answered' : ($a->sip_code ?? 'no answer').($a->hangup_cause ? " ({$a->hangup_cause})" : ''));
        }

        return $lines === [] ? '' : ' Carriers tried:'.implode(';', $lines).'.';
    }

    /**
     * The FreeSWITCH log's lines from the last $minutes that contain $query
     * (a line without its own time, such as a SIP trace, goes with the line
     * before it).
     *
     * @return array{lines: list<string>, readable: bool}
     */
    public function freeswitch(string $query, int $minutes, ?CarbonImmutable $now = null): array
    {
        $file = $this->logFile ?? (string) config('softswitch.freeswitch.log_file');
        $h = @fopen($file, 'rb');
        if ($h === false) {
            return ['lines' => [], 'readable' => false];
        }
        try {
            $size = (int) fstat($h)['size'];
            fseek($h, max(0, $size - self::LOG_BYTES));
            $text = (string) stream_get_contents($h);
        } finally {
            fclose($h);
        }
        if ($size > self::LOG_BYTES) {
            $text = substr($text, (int) strpos($text, "\n") + 1); // a partial first line
        }

        // FreeSWITCH writes local time: "2026-12-04 19:26:01.123456 [INFO] ...".
        $since = ($now ?? CarbonImmutable::now())->subMinutes($minutes)->setTimezone(self::serverTimezone())->format('Y-m-d H:i:s');
        $needle = mb_strtolower(trim($query));
        $lines = [];
        $inWindow = false;
        $keepingEntry = false;
        foreach (explode("\n", $text) as $line) {
            // A call's lines start with its UUID: "<uuid> 2026-12-04 19:26:01.833101 89.93% [NOTICE] ...".
            if (preg_match('/^(?:[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12} )?(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)/', $line, $m)) {
                $inWindow = $m[1] >= $since;
                $keepingEntry = $inWindow && ($needle === '' || str_contains(mb_strtolower($line), $needle));
            } elseif ($line !== '' && $inWindow && ! $keepingEntry && $needle !== '' && str_contains(mb_strtolower($line), $needle)) {
                $keepingEntry = true; // a match inside a multi-line entry
            }
            if ($keepingEntry && $line !== '') {
                $lines[] = mb_strcut($line, 0, 4000);
                if (count($lines) > 4 * self::LIMIT) {
                    $lines = array_slice($lines, -2 * self::LIMIT);
                }
            }
        }

        return ['lines' => array_slice($lines, -2 * self::LIMIT), 'readable' => true];
    }

    /** The server's own time zone (FreeSWITCH logs in it), from /etc/localtime; UTC if unknown. */
    public static function serverTimezone(): string
    {
        $link = @readlink('/etc/localtime');
        if (is_string($link) && preg_match('#zoneinfo/(.+)$#', $link, $m) && in_array($m[1], timezone_identifiers_list(), true)) {
            return $m[1];
        }

        return 'UTC';
    }
}
