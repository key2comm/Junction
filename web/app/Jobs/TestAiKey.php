<?php

namespace App\Jobs;

use App\Services\Ai\AiClient;
use App\Services\Ai\AiException;
use App\Support\Settings;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Settings → API Keys → Test: one tiny request, and the result shown on the page. */
class TestAiKey implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(public string $provider)
    {
        $this->onQueue('ai');
    }

    public function handle(): void
    {
        try {
            $reply = AiClient::for($this->provider)->reply('You are a connection test. Answer with the single word OK.',
                [['role' => 'user', 'content' => 'Connection test: reply OK.']], 2000);
            $status = ['ok' => true, 'message' => "Connected ({$reply->model}).", 'at' => now()->toIso8601String()];
        } catch (AiException $e) {
            $status = ['ok' => false, 'message' => $e->getMessage(), 'at' => now()->toIso8601String()];
        } catch (Throwable $e) {
            report($e);
            $status = ['ok' => false, 'message' => 'The test failed: '.class_basename($e).'.', 'at' => now()->toIso8601String()];
        }
        Settings::put(["ai.{$this->provider}_status" => $status]);
    }
}
