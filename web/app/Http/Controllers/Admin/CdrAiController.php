<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\RunAiDiagnosis;
use App\Models\AiDiagnosis;
use App\Models\Cdr;
use App\Support\AiSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Call records → a call → Diagnose with AI (opens in its own tab). The admin
 * says what was reported ("no audio"), picks ChatGPT or Claude, and the AI
 * reads the call record, media statistics and SIP capture and writes a
 * report; follow-up questions continue the conversation. The AI is asked by
 * a queued job (php-fpm can't reach the internet), so the page polls.
 */
class CdrAiController extends Controller
{
    public function show(Request $request, Cdr $cdr): Response
    {
        $diagnoses = AiDiagnosis::query()->with('user:id,name')->where('cdr_id', $cdr->id)->orderBy('id')->get();
        $open = $request->integer('diagnosis') ?: $diagnoses->last()?->id;

        return Inertia::render('cdrs/Ai', [
            'cdr' => [
                ...$cdr->only(['id', 'uuid', 'direction', 'caller', 'callee', 'destination', 'started_at', 'billsec', 'sip_code', 'hangup_cause']),
                'flow' => $cdr->flow(),
                'has_pcap' => $cdr->pcap_path !== null,
                'has_media' => $cdr->media !== null,
            ],
            'providers' => collect(AiSettings::forPage())->where('configured', true)->map(fn ($p) => [
                'id' => $p['id'], 'label' => $p['label'], 'company' => $p['company'], 'model' => $p['model'],
            ])->values(),
            'diagnoses' => $diagnoses->map(fn (AiDiagnosis $d) => [
                ...$d->only(['id', 'provider', 'model', 'status', 'messages', 'error', 'usage', 'created_at']),
                'label' => AiSettings::PROVIDERS[$d->provider]['label'] ?? $d->provider,
                'user' => $d->user?->name,
            ]),
            'open' => $open,
        ]);
    }

    public function store(Request $request, Cdr $cdr): RedirectResponse
    {
        $data = $request->validate([
            'provider' => ['required', Rule::in(AiSettings::configured())],
            'notes' => ['nullable', 'string', 'max:4000'],
        ], ['provider.in' => 'Add an API key for that AI in Settings → API Keys first.']);

        $diagnosis = AiDiagnosis::query()->create([
            'cdr_id' => $cdr->id, 'user_id' => $request->user()->id, 'provider' => $data['provider'],
            'model' => AiSettings::model($data['provider']), 'status' => 'thinking',
            'messages' => [['role' => 'user', 'content' => trim((string) ($data['notes'] ?? '')), 'at' => now()->toIso8601String()]],
        ]);
        RunAiDiagnosis::dispatch($diagnosis->id);

        return to_route('cdrs.ai.show', ['cdr' => $cdr->id, 'diagnosis' => $diagnosis->id]);
    }

    /** A follow-up question in the same conversation. */
    public function reply(Request $request, Cdr $cdr, AiDiagnosis $diagnosis): RedirectResponse
    {
        abort_unless($diagnosis->cdr_id === $cdr->id, 404);
        $data = $request->validate(['message' => ['required', 'string', 'max:4000']], ['message.required' => 'Type your question.']);
        abort_if($diagnosis->status === 'thinking', 409, 'The AI is still answering.');
        abort_unless(in_array($diagnosis->provider, AiSettings::configured(), true), 422, 'That AI\'s API key has been removed (Settings → API Keys).');

        $diagnosis->forceFill(['status' => 'thinking', 'error' => null]);
        // After a failed answer, the question is asked again rather than piling up unanswered.
        if (($diagnosis->messages[array_key_last($diagnosis->messages)]['role'] ?? null) === 'user' && count($diagnosis->messages) > 1) {
            $messages = $diagnosis->messages;
            array_pop($messages);
            $diagnosis->messages = $messages;
        }
        $diagnosis->addMessage('user', trim($data['message']));
        RunAiDiagnosis::dispatch($diagnosis->id);

        return to_route('cdrs.ai.show', ['cdr' => $cdr->id, 'diagnosis' => $diagnosis->id]);
    }

    /** Ask again after a failure (the last question stays). */
    public function retry(Cdr $cdr, AiDiagnosis $diagnosis): RedirectResponse
    {
        abort_unless($diagnosis->cdr_id === $cdr->id && $diagnosis->status === 'failed', 404);
        $diagnosis->forceFill(['status' => 'thinking', 'error' => null])->save();
        RunAiDiagnosis::dispatch($diagnosis->id);

        return to_route('cdrs.ai.show', ['cdr' => $cdr->id, 'diagnosis' => $diagnosis->id]);
    }
}
