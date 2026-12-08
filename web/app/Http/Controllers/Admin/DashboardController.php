<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\CheckForUpdates;
use App\Models\Account;
use App\Models\Alert;
use App\Models\Invoice;
use App\Models\VendorInvoice;
use App\Services\HighAvailability;
use App\Services\LiveCalls;
use App\Services\MailSettings;
use App\Services\SystemStats;
use App\Services\UpdateCheck;
use App\Support\AdminAreas;
use App\Support\Billing;
use App\Support\CallStats;
use App\Support\CdrFilters;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $now = CarbonImmutable::now('UTC');
        $last24h = CdrController::summary(new CdrFilters($now->subDay(), $now, []));

        // The billing lists are hidden while billing is off, and from admins whose level excludes billing.
        $billing = Billing::enabled() && $request->user()->adminAccess(AdminAreas::BILLING) !== null;
        $low = ! $billing ? [] : Account::query()->customers()->where('status', 'active')->whereNotNull('low_balance_alerted_at')
            ->orderBy('low_balance_alerted_at')->limit(20)->get()
            ->map(fn (Account $a) => [
                ...$a->only(['id', 'code', 'name', 'currency', 'low_balance_threshold', 'low_balance_alerted_at']),
                'available' => $a->availableFundsNow(),
            ]);

        return Inertia::render('Dashboard', [
            'last24h' => $last24h,
            // activeCalls, today, month, week, hours: in the viewer's own time zone (Settings → Profile).
            ...(new CallStats($request->user()->timezone ?: 'UTC'))->all(),
            'activeCalls' => self::callsInProgress(),
            'system' => SystemStats::current(),
            'host' => app(SystemStats::class)->host(),
            'update' => UpdateCheck::last(),
            // High availability (main server with a backup): is the backup in sync?
            'ha' => HighAvailability::dashboard(),
            'lowBalance' => $low,
            'unpaid' => ! $billing ? [] : Invoice::query()->where('status', 'issued')->where('amount_due', '>', 0)->orderBy('due_at')->limit(10)
                ->get(['id', 'number', 'account_code', 'account_name', 'currency', 'amount_due', 'due_at']),
            'disputes' => ! $billing ? [] : VendorInvoice::query()->where('status', '!=', 'accepted')->with('account:id,code')->orderBy('period_start')->limit(10)
                ->get(['id', 'account_id', 'reference', 'status', 'amount', 'our_amount', 'currency'])
                ->map(fn ($i) => [...$i->only(['id', 'reference', 'status', 'currency']), 'vendor' => $i->account->code, 'difference' => $i->difference()]),
            'alerts' => Alert::query()->whereIn('status', ['open', 'acknowledged'])->orderByRaw("CASE status WHEN 'open' THEN 0 ELSE 1 END")
                ->orderByDesc('opened_at')->limit(8)->get(['id', 'type', 'severity', 'status', 'title', 'action_taken', 'opened_at']),
            'mailConfigured' => MailSettings::configured(),
            'currency' => Account::query()->groupBy('currency')->orderByRaw('count(*) desc')->value('currency') ?? 'USD',
        ]);
    }

    /** Dashboard → App version → Check now (runs on the queue; the dashboard refreshes itself). */
    public function checkForUpdates(): RedirectResponse
    {
        CheckForUpdates::dispatch();
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Checking GitHub for a newer version…']);

        return back();
    }

    /**
     * Calls in progress of every kind (customer, DID, PBX) from the live calls
     * snapshot, which the scheduler refreshes every 5 s while someone looks.
     * active_calls only holds routed customer calls, so it is only the
     * fallback until the first snapshot after the page opens.
     */
    private static function callsInProgress(): int
    {
        LiveCalls::watch();
        $snapshot = LiveCalls::snapshot();
        if ($snapshot['at'] && CarbonImmutable::parse($snapshot['at'])->greaterThan(now()->subSeconds(30))) {
            return count($snapshot['calls']);
        }

        return DB::table('active_calls')->count();
    }
}
