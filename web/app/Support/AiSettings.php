<?php

namespace App\Support;

/**
 * Settings → API Keys: the AI providers' API keys (encrypted with the app key,
 * never sent to the browser) and the model each uses. A provider is usable
 * once its key is saved.
 */
final class AiSettings
{
    public const PROVIDERS = [
        'openai' => ['label' => 'ChatGPT', 'company' => 'OpenAI', 'default_model' => 'gpt-5'],
        'anthropic' => ['label' => 'Claude', 'company' => 'Anthropic', 'default_model' => 'claude-opus-5-5'],
    ];

    public static function key(string $provider): ?string
    {
        return isset(self::PROVIDERS[$provider]) ? Settings::get("ai.{$provider}_key") : null;
    }

    public static function model(string $provider): string
    {
        return (string) (Settings::get("ai.{$provider}_model") ?: self::PROVIDERS[$provider]['default_model']);
    }

    /** @return list<string> providers with a key, in PROVIDERS order */
    public static function configured(): array
    {
        return array_values(array_filter(array_keys(self::PROVIDERS), fn ($p) => self::key($p) !== null));
    }

    /** The last connection check: ['ok' => bool, 'message' => string, 'at' => ISO time] or null. */
    public static function status(string $provider): ?array
    {
        $status = Settings::get("ai.{$provider}_status");

        return is_array($status) ? $status : null;
    }

    /** For pages: each provider's name, whether a key is saved (and its last 4 characters), model and last check. */
    public static function forPage(): array
    {
        return collect(self::PROVIDERS)->map(fn ($p, $id) => [
            'id' => $id,
            'label' => $p['label'],
            'company' => $p['company'],
            'configured' => ($key = self::key($id)) !== null,
            'key_hint' => $key !== null ? '…'.substr($key, -4) : null,
            'model' => self::model($id),
            'default_model' => $p['default_model'],
            'status' => self::status($id),
        ])->values()->all();
    }
}
