<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Jobs\TestAiKey;
use App\Support\AiSettings;
use App\Support\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings → API Keys: the AI providers' keys (ChatGPT, Claude) used to
 * diagnose calls and write reports. Keys are write-only: stored encrypted,
 * only their last 4 characters ever shown. Saving one tests it.
 */
class AiKeyController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('settings/ApiKeys', ['providers' => AiSettings::forPage()]);
    }

    public function update(Request $request, string $provider): RedirectResponse
    {
        abort_unless(isset(AiSettings::PROVIDERS[$provider]), 404);
        $request->merge(['key' => trim((string) $request->input('key')), 'model' => trim((string) $request->input('model'))]);
        $data = $request->validate([
            'key' => [AiSettings::key($provider) === null ? 'required' : 'nullable', 'string', 'min:20', 'max:300', 'regex:/^[A-Za-z0-9_\-\.]+$/'],
            'model' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9._:\-]+$/'],
        ], [
            'key.required' => 'Paste the API key.',
            'key.min' => "That doesn't look like a whole API key.",
            'key.regex' => 'An API key has only letters, digits, dashes, dots and underscores (no spaces).',
            'model.regex' => 'A model name has only letters, digits, dots, dashes, colons and underscores.',
        ]);

        $values = ["ai.{$provider}_model" => $data['model'] ?: null, "ai.{$provider}_status" => ['checking' => true, 'at' => now()->toIso8601String()]];
        if (($data['key'] ?? '') !== '') {
            $values["ai.{$provider}_key"] = $data['key'];
        }
        Settings::put($values);
        TestAiKey::dispatch($provider);
        Inertia::flash('toast', ['type' => 'success', 'message' => AiSettings::PROVIDERS[$provider]['label'].' saved. Testing the key…']);

        return to_route('ai-keys.index');
    }

    public function test(string $provider): RedirectResponse
    {
        abort_unless(isset(AiSettings::PROVIDERS[$provider]) && AiSettings::key($provider) !== null, 404);
        Settings::put(["ai.{$provider}_status" => ['checking' => true, 'at' => now()->toIso8601String()]]);
        TestAiKey::dispatch($provider);

        return to_route('ai-keys.index');
    }

    public function destroy(string $provider): RedirectResponse
    {
        abort_unless(isset(AiSettings::PROVIDERS[$provider]), 404);
        Settings::put(["ai.{$provider}_key" => null, "ai.{$provider}_status" => null]);
        Inertia::flash('toast', ['type' => 'success', 'message' => AiSettings::PROVIDERS[$provider]['label'].' API key removed.']);

        return to_route('ai-keys.index');
    }
}
