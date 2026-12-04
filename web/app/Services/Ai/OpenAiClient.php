<?php

namespace App\Services\Ai;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

/** ChatGPT, through OpenAI's Responses API (POST /v1/responses). */
class OpenAiClient extends AiClient
{
    public const URL = 'https://api.openai.com/v1/responses';

    public function reply(string $system, array $messages, int $maxTokens = 16000): AiReply
    {
        try {
            $response = Http::withToken($this->apiKey)->acceptJson()->timeout(600)->retry(2, 2000, fn ($e) => $e instanceof ConnectionException
                    || ($e instanceof RequestException && ($e->response->serverError() || $e->response->status() === 429)), throw: false)
                ->post(self::URL, [
                    'model' => $this->model,
                    'instructions' => $system,
                    'input' => array_map(fn ($m) => ['role' => $m['role'], 'content' => $m['content']], $messages),
                    'max_output_tokens' => $maxTokens,
                ]);
        } catch (ConnectionException) {
            throw new AiException("Couldn't reach OpenAI (api.openai.com). Check the server's internet access.");
        }

        if (! $response->successful()) {
            $detail = (string) ($response->json('error.message') ?? '');
            throw new AiException(match ($response->status()) {
                401 => 'OpenAI refused the ChatGPT API key. Check it in Settings → API Keys.',
                404 => "OpenAI doesn't know the model \"{$this->model}\" (or this key can't use it). Check it in Settings → API Keys.",
                429 => 'OpenAI is rate-limiting this key, or its quota or credit has run out. '.$detail,
                default => 'OpenAI returned an error ('.$response->status().'): '.$detail,
            });
        }

        $text = '';
        foreach ((array) $response->json('output', []) as $item) {
            if (($item['type'] ?? null) !== 'message') {
                continue;
            }
            foreach ((array) ($item['content'] ?? []) as $part) {
                if (($part['type'] ?? null) === 'output_text') {
                    $text .= $part['text'] ?? '';
                } elseif (($part['type'] ?? null) === 'refusal') {
                    throw new AiException('ChatGPT declined to answer this request.');
                }
            }
        }
        if ($response->json('status') === 'incomplete') {
            $reason = (string) $response->json('incomplete_details.reason', 'unknown');
            if (trim($text) === '') {
                throw new AiException("ChatGPT stopped before answering ({$reason}).");
            }
            $text .= "\n\n*(The answer was cut off: {$reason}.)*";
        }

        return new AiReply(trim($text), [
            'input' => (int) $response->json('usage.input_tokens', 0),
            'output' => (int) $response->json('usage.output_tokens', 0),
        ], (string) $response->json('model', $this->model));
    }
}
