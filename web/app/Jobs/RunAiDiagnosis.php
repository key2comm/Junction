<?php

namespace App\Jobs;

use App\Models\AiDiagnosis;
use App\Services\Ai\AiClient;
use App\Services\Ai\AiException;
use App\Services\Ai\CallDiagnosis;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Asks the AI for its next answer in a call diagnosis. Runs on the "ai" queue
 * (its own worker, softswitch-queue-ai: an answer can take minutes and must
 * not hold up the switch's other jobs), because php-fpm may not open network
 * connections.
 */
class RunAiDiagnosis implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public int $diagnosisId)
    {
        $this->onQueue('ai');
    }

    public function handle(): void
    {
        $diagnosis = AiDiagnosis::query()->find($this->diagnosisId);
        if (! $diagnosis || $diagnosis->status !== 'thinking') {
            return;
        }
        try {
            $cdr = $diagnosis->cdr() ?? throw new AiException('The call record no longer exists.');
            // The call's facts go with the first message; later ones are follow-up questions.
            $messages = [];
            foreach ($diagnosis->messages as $i => $m) {
                $messages[] = ['role' => $m['role'], 'content' => $i === 0 ? CallDiagnosis::context($cdr, $m['content']) : $m['content']];
            }
            $reply = AiClient::for($diagnosis->provider)->reply(CallDiagnosis::SYSTEM, $messages);
            $usage = $diagnosis->usage ?? ['input' => 0, 'output' => 0];
            $diagnosis->forceFill([
                'status' => 'done', 'error' => null, 'model' => $reply->model,
                'usage' => ['input' => $usage['input'] + $reply->usage['input'], 'output' => $usage['output'] + $reply->usage['output']],
            ]);
            $diagnosis->addMessage('assistant', $reply->text !== '' ? $reply->text : '(The AI returned an empty answer.)');
        } catch (AiException $e) {
            $diagnosis->forceFill(['status' => 'failed', 'error' => $e->getMessage()])->save();
        } catch (Throwable $e) {
            report($e);
            $diagnosis->forceFill(['status' => 'failed', 'error' => 'Something went wrong asking the AI: '.class_basename($e).'.'])->save();
        }
    }

    /** The worker gave up (e.g. timed out): don't leave the page waiting. */
    public function failed(?Throwable $e): void
    {
        AiDiagnosis::query()->whereKey($this->diagnosisId)->where('status', 'thinking')
            ->update(['status' => 'failed', 'error' => 'The AI took too long to answer. Try again.']);
    }
}
