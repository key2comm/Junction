<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Admin\PbxController;
use App\Http\Controllers\Controller;
use App\Jobs\SyncSwitchConfig;
use App\Models\ErrorMessage;
use App\Support\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Settings → Error messages: what callers hear when a call to one of our DIDs is refused. */
class ErrorMessagesController extends Controller
{
    public function edit(): Response
    {
        $saved = ErrorMessage::query()->get()->keyBy('reason');

        return Inertia::render('settings/ErrorMessages', [
            'answer' => (bool) Settings::get(ErrorMessage::ANSWER, true),
            'messages' => collect(ErrorMessage::REASONS)->map(fn (array $r, string $reason) => [
                'reason' => $reason, ...$r,
                'mode' => $saved[$reason]->mode ?? 'builtin',
                'has_file' => (bool) ($saved[$reason]->file ?? null),
            ])->values(),
        ]);
    }

    /** How the messages play: on an answered call (the default), or as early media. */
    public function playback(Request $request): RedirectResponse
    {
        $data = $request->validate(['answer' => ['required', 'boolean']]);
        Settings::put([ErrorMessage::ANSWER => (bool) $data['answer']]); // read by softswitch_error_answer()
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Error messages: saved.']);

        return to_route('error-messages.edit');
    }

    public function update(Request $request, string $reason): RedirectResponse
    {
        abort_unless(isset(ErrorMessage::REASONS[$reason]), 404);
        $data = $request->validate([
            'mode' => ['required', Rule::in(ErrorMessage::MODES)],
            'file' => ['nullable', 'file', 'max:10240'],
        ]);
        $message = ErrorMessage::query()->firstOrNew(['reason' => $reason]);
        $old = $message->file;

        if ($file = $request->file('file')) {
            if (! PbxController::isWav($file->getRealPath())) {
                throw ValidationException::withMessages(['file' => 'Upload a WAV file (PCM, 8-48 kHz).']);
            }
            $name = 'err-'.$reason.'-'.Str::lower(Str::random(16)).'.wav';
            Storage::disk('local')->putFileAs(ErrorMessage::PATH, $file, $name);
            $message->file = $name;
        }
        if ($data['mode'] === 'custom' && ! $message->file) {
            throw ValidationException::withMessages(['file' => 'Upload your recording.']);
        }
        $message->mode = $data['mode'];
        $message->save();
        if ($old && $message->file !== $old) {
            Storage::disk('local')->delete(ErrorMessage::PATH."/{$old}");
        }
        SyncSwitchConfig::soon(); // copies the recording to FreeSWITCH

        Inertia::flash('toast', ['type' => 'success', 'message' => ErrorMessage::REASONS[$reason]['label'].': saved.']);

        return to_route('error-messages.edit');
    }

    public function audio(string $reason): StreamedResponse
    {
        $file = ErrorMessage::query()->find($reason)?->file;
        abort_unless($file && ErrorMessage::validName($file) && Storage::disk('local')->exists(ErrorMessage::PATH."/{$file}"), 404);

        return Storage::disk('local')->response(ErrorMessage::PATH."/{$file}", "{$reason}.wav", ['Content-Type' => 'audio/wav']);
    }
}
