<?php

namespace App\Jobs;

use App\Services\LogSearch;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Settings → Logs: one search, run on the queue (php-fpm doesn't read the
 * capture or FreeSWITCH's log: SELinux). The page polls for the result.
 */
class SearchLogs implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public string $token, public string $source, public string $query, public int $minutes) {}

    public static function key(string $token): string
    {
        return "logs.search.{$token}";
    }

    public function handle(LogSearch $search): void
    {
        try {
            $result = $this->source === 'sip' ? $search->sip($this->query, $this->minutes) : $search->freeswitch($this->query, $this->minutes);
            $result = ['state' => 'done', ...$result];
        } catch (Throwable $e) {
            report($e);
            $result = ['state' => 'failed', 'error' => 'The search failed: '.class_basename($e).'.'];
        }
        Cache::put(self::key($this->token), [...$result, 'source' => $this->source, 'query' => $this->query, 'minutes' => $this->minutes,
            'at' => now()->toIso8601String()], now()->addMinutes(30));
    }
}
