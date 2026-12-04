<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Jobs\SearchLogs;
use App\Support\Captures;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings → Logs: search the SIP messages the switch saw (the raw capture,
 * Settings → Call captures) or FreeSWITCH's log, by IP, number, username or
 * Call-ID. Searches run on the queue; the page polls for the result.
 */
class LogController extends Controller
{
    public const WINDOWS = [5 => 'Last 5 minutes', 15 => 'Last 15 minutes', 60 => 'Last hour', 360 => 'Last 6 hours', 1440 => 'Last 24 hours'];

    public const SOURCES = ['sip' => 'SIP messages', 'freeswitch' => 'FreeSWITCH log'];

    public function index(Request $request): Response
    {
        $token = (string) $request->query('search', '');
        $result = preg_match('/^[A-Za-z0-9]{24}$/', $token) ? Cache::get(SearchLogs::key($token)) : null;

        return Inertia::render('settings/Logs', [
            'sources' => self::SOURCES,
            'windows' => self::WINDOWS,
            'captures' => Captures::enabled(),
            'search' => $result ? ['token' => $token, ...$result] : null,
        ]);
    }

    public function search(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'source' => ['required', 'in:'.implode(',', array_keys(self::SOURCES))],
            'text' => ['nullable', 'string', 'max:200'],
            'minutes' => ['required', 'integer', 'in:'.implode(',', array_keys(self::WINDOWS))],
        ]);
        $token = Str::random(24);
        $query = trim((string) ($data['text'] ?? ''));
        Cache::put(SearchLogs::key($token), ['state' => 'searching', 'source' => $data['source'], 'query' => $query, 'minutes' => (int) $data['minutes']], now()->addMinutes(30));
        SearchLogs::dispatch($token, $data['source'], $query, (int) $data['minutes']);

        return to_route('logs.index', ['search' => $token]);
    }
}
