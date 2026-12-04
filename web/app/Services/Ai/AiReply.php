<?php

namespace App\Services\Ai;

/** One answer from an AI provider. */
final class AiReply
{
    /** @param  array{input: int, output: int}  $usage  tokens */
    public function __construct(public readonly string $text, public readonly array $usage, public readonly string $model) {}
}
