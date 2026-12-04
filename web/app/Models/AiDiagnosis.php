<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Call records → a call → Diagnose with AI: one conversation with ChatGPT or
 * Claude about one call. messages: [{role: user|assistant, content, at}]; the
 * first user message is the admin's notes (the call's details are added when
 * it's sent, see App\Services\Ai\CallDiagnosis). status: thinking while the
 * AI is answering, then done or failed (error says why).
 */
#[Fillable(['cdr_id', 'user_id', 'provider', 'model', 'status', 'messages', 'error', 'usage'])]
class AiDiagnosis extends Model
{
    protected function casts(): array
    {
        return ['messages' => 'array', 'usage' => 'array'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function cdr(): ?Cdr
    {
        return Cdr::query()->find($this->cdr_id);
    }

    /** Add a message and save. */
    public function addMessage(string $role, string $content): void
    {
        $this->messages = [...($this->messages ?? []), ['role' => $role, 'content' => $content, 'at' => now()->toIso8601String()]];
        $this->save();
    }
}
