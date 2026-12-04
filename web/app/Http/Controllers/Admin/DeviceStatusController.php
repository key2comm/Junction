<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Endpoint;
use App\Services\Freeswitch\Registrations;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Routing → Device status: the devices reached over a SIP trunk (username &
 * password), and whether each is registered with the switch right now. The
 * scheduler reads the registrations every 15 seconds (php-fpm can't ask
 * FreeSWITCH: SELinux), so this only reads its latest reading.
 */
class DeviceStatusController extends Controller
{
    public function index(): Response
    {
        $latest = Registrations::latest();
        $registered = $latest['users'] ?? null;

        $devices = Endpoint::query()->with('account:id,name,code')
            ->where('kind', 'device')->whereNotNull('sip_username')
            ->orderBy('name')->get()
            ->map(function (Endpoint $e) use ($registered) {
                $regs = $registered[strtolower((string) $e->sip_username)] ?? [];

                return [
                    ...$e->only(['id', 'name', 'enabled', 'sip_username']),
                    'account' => $e->account?->only(['id', 'name', 'code']),
                    'connected' => $registered === null ? null : $regs !== [],
                    'registrations' => $regs,
                ];
            })
            // Not connected first: those are the ones to look at.
            ->sortBy(fn ($d) => [$d['connected'] === true ? 1 : 0, mb_strtolower($d['name'])])->values();

        return Inertia::render('endpoints/Status', [
            'devices' => $devices,
            // False: no status is known. Why: FreeSWITCH didn't answer, or no recent reading (the scheduler stopped).
            'available' => $registered !== null,
            'problem' => $latest === null ? 'stale' : ($registered === null ? 'freeswitch' : null),
            'checkedAt' => $latest['at'] ?? null,
        ]);
    }
}
