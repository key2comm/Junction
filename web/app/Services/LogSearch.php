<?php

namespace App\Services;

use App\Services\Ai\SipMessages;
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

        return [
            'messages' => array_map(fn ($m) => [...$m, 'summary' => strtok($m['text'], "\n") ?: ''], array_slice($messages, -self::LIMIT)),
            'files' => count($files),
            'captures' => Captures::enabled(),
        ];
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
