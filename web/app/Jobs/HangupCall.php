<?php

namespace App\Jobs;

use App\Services\Freeswitch\EventSocket;
use App\Services\Freeswitch\FreeswitchNodes;
use App\Services\LiveCalls;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Hang up a customer call in progress (both legs end), on whichever FreeSWITCH node it is. */
class HangupCall implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public string $uuid, public ?int $userId = null) {}

    public function handle(EventSocket $esl, LiveCalls $live, ?FreeswitchNodes $nodes = null): void
    {
        $nodes ??= new FreeswitchNodes($esl);
        $reply = '';
        $on = null;
        foreach ($nodes->all() as $name => $socket) {
            try {
                $reply = trim($socket->api("uuid_kill {$this->uuid} NORMAL_CLEARING"));
            } catch (Throwable $e) {
                if ($name === FreeswitchNodes::MAIN) {
                    throw $e;
                }
                $reply = "-ERR {$e->getMessage()}";

                continue;
            }
            $on = $name;
            // Not on this node: try the next one.
            if (! str_contains($reply, 'No such channel')) {
                break;
            }
        }
        Log::info('Call hung up from the admin UI', ['uuid' => $this->uuid, 'user_id' => $this->userId, 'node' => $on, 'reply' => $reply]);
        $live->refresh();
    }
}
