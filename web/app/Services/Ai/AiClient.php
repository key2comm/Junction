<?php

namespace App\Services\Ai;

use App\Support\AiSettings;

/**
 * Talks to one AI provider. Only called from queued jobs and the scheduler:
 * php-fpm may not open network connections (SELinux).
 */
abstract class AiClient
{
    public function __construct(protected string $apiKey, protected string $model) {}

    /** The client for a provider with a saved key. */
    public static function for(string $provider): self
    {
        $key = AiSettings::key($provider) ?? throw new AiException('No API key is saved for '.(AiSettings::PROVIDERS[$provider]['label'] ?? $provider).' (Settings → API Keys).');

        return match ($provider) {
            'anthropic' => new ClaudeClient($key, AiSettings::model($provider)),
            'openai' => new OpenAiClient($key, AiSettings::model($provider)),
            default => throw new AiException("Unknown AI provider {$provider}."),
        };
    }

    /**
     * @param  list<array{role: 'user'|'assistant', content: string}>  $messages  the conversation so far, ending with the user's turn
     *
     * @throws AiException
     */
    abstract public function reply(string $system, array $messages, int $maxTokens = 16000): AiReply;
}
