<?php

namespace App\Services\Ai;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\BadRequestException;
use Anthropic\Core\Exceptions\NotFoundException;
use Anthropic\Core\Exceptions\PermissionDeniedException;
use Anthropic\Core\Exceptions\RateLimitException;
use Psr\Http\Client\ClientInterface;

/**
 * Claude, through the official Anthropic PHP SDK. Adaptive thinking at high
 * effort (a diagnosis is reasoning work), the fixed system prompt cached, and
 * server-side fallback to another model if Claude declines for policy reasons.
 */
class ClaudeClient extends AiClient
{
    /** Tests only: a PSR-18 client that stands in for the network. */
    public static ?ClientInterface $transporter = null;

    public function reply(string $system, array $messages, int $maxTokens = 16000): AiReply
    {
        $client = new Client(apiKey: $this->apiKey, requestOptions: array_filter(['timeout' => 600, 'maxRetries' => 2, 'transporter' => self::$transporter]));

        try {
            $message = $client->beta->messages->create(
                maxTokens: $maxTokens,
                messages: $messages,
                model: $this->model,
                system: [['type' => 'text', 'text' => $system, 'cacheControl' => ['type' => 'ephemeral']]],
                thinking: ['type' => 'adaptive'],
                outputConfig: ['effort' => 'high'],
                fallbacks: 'default',
                betas: ['server-side-fallback-2026-07-01'],
            );
        } catch (AuthenticationException) {
            throw new AiException('Anthropic refused the Claude API key. Check it in Settings → API Keys.');
        } catch (PermissionDeniedException $e) {
            throw new AiException('Anthropic refused the request (permission): '.$e->getMessage());
        } catch (NotFoundException) {
            throw new AiException("Anthropic doesn't know the model \"{$this->model}\". Check it in Settings → API Keys.");
        } catch (RateLimitException) {
            throw new AiException('Anthropic is rate-limiting this API key right now. Try again in a minute.');
        } catch (BadRequestException $e) {
            throw new AiException('Anthropic rejected the request: '.$e->getMessage());
        } catch (APIStatusException $e) {
            throw new AiException('Anthropic returned an error ('.($e->type?->value ?? 'unknown').'). Try again shortly.');
        } catch (APIConnectionException) {
            throw new AiException("Couldn't reach Anthropic (api.anthropic.com). Check the server's internet access.");
        }

        if ($message->stopReason === 'refusal') {
            throw new AiException('Claude declined to answer this request.');
        }
        $text = '';
        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $text .= $block->text;
            }
        }
        if ($message->stopReason === 'max_tokens') {
            $text .= "\n\n*(The answer was cut off at its length limit.)*";
        }

        return new AiReply(trim($text), [
            'input' => (int) $message->usage->inputTokens + (int) ($message->usage->cacheReadInputTokens ?? 0) + (int) ($message->usage->cacheCreationInputTokens ?? 0),
            'output' => (int) $message->usage->outputTokens,
        ], (string) $message->model);
    }
}
