<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Endpoint;
use App\Services\Freeswitch\Registrations;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Routing → Device status: the devices reached over a SIP trunk (username &
 * password), and whether each is registered with the switch right now.
 */
class DeviceStatusController extends Controller
{
    public function index(Registrations $registrations): Response
    {
        $registered = $registrations->byUsername();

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
            // False: FreeSWITCH couldn't be asked, so no status is known.
            'available' => $registered !== null,
            'checkedAt' => now()->toIso8601String(),
        ]);
    }
}
