<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AccountStatus;
use App\Enums\BillingType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AccountRequest;
use App\Enums\Transport;
use App\Models\Account;
use App\Models\BlockedNumber;
use App\Models\BillingCharge;
use App\Models\BillingItem;
use App\Models\BillingProfile;
use App\Models\Endpoint;
use App\Models\Invoice;
use App\Models\RateDeck;
use App\Models\RoutingPlan;
use App\Models\Trunk;
use App\Models\User;
use App\Services\BillingCharges;
use App\Services\StirShaken;
use App\Services\IncludedMinutes;
use App\Services\Router;
use App\Services\Taxes;
use App\Support\AdminAreas;
use App\Support\AdminRole;
use App\Support\Billing;
use App\Support\ClientDefaults;
use App\Support\Currencies;
use App\Support\DialCountries;
use App\Support\TaxRegions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Accounts. Billing → Accounts lists everyone and creates customers;
 * Routing → Carriers (/carriers, scope "carrier") lists and creates carriers.
 */
class AccountController extends Controller
{
    private static function carrierScope(Request $request): bool
    {
        return $request->route('scope') === 'carrier';
    }

    public function index(Request $request): Response
    {
        $carriers = self::carrierScope($request);
        if ($carriers) {
            $request->merge(['role' => 'vendor']);
        }
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'role' => ['nullable', 'in:customer,vendor'],
            'status' => ['nullable', 'in:'.implode(',', AccountStatus::values())],
        ]);

        $accounts = Account::query()
            ->when($filters['q'] ?? null, fn ($q, $term) => $q->where(fn ($q) => $q
                ->whereLike('name', "%{$term}%", caseSensitive: false)
                ->orWhereLike('code', "%{$term}%", caseSensitive: false)))
            ->when(($filters['role'] ?? null) === 'customer', fn ($q) => $q->customers())
            ->when(($filters['role'] ?? null) === 'vendor', fn ($q) => $q->vendors())
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->withCount('gateways')
            ->orderBy('name')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (Account $a) => [
                'id' => $a->id,
                'name' => $a->name,
                'code' => $a->code,
                'is_customer' => $a->is_customer,
                'is_vendor' => $a->is_vendor,
                'status' => $a->status->value,
                'billing_type' => $a->billing_type->value,
                'currency' => $a->currency,
                'balance' => $a->balance,
                'available' => $a->availableFunds(),
                'gateways_count' => $a->gateways_count,
            ]);

        return Inertia::render('accounts/Index', [
            'scope' => $carriers ? 'carrier' : 'all',
            'accounts' => $accounts,
            'filters' => (object) ($carriers ? array_diff_key($filters, ['role' => true]) : $filters),
        ]);
    }

    /** New customer (Billing → Accounts) or, at /carriers/create, new carrier. */
    public function create(Request $request): Response
    {
        $carrier = self::carrierScope($request);

        return Inertia::render('accounts/Create', [
            ...$this->formOptions(),
            'role' => $carrier ? 'carrier' : 'customer',
            // Settings → Client defaults pre-fill a new customer (carriers keep the built-in values).
            'defaults' => $carrier ? null : ClientDefaults::get(),
        ]);
    }

    public function store(AccountRequest $request): RedirectResponse
    {
        $data = $request->validated();
        // New customers may call Canada and the USA only, unless the form says otherwise.
        $data['dialing_scope'] ??= 'nanp';
        $carrier = $data['is_vendor'] ? $this->carrierSettings($request) : null;
        $profileId = $data['is_customer'] ? ($data['billing_profile_id'] ?? null) : null;
        unset($data['billing_profile_id']);
        $account = DB::transaction(function () use ($data, $carrier, $profileId, $request) {
            $account = Account::create($data);
            if ($carrier !== null) {
                $account->ensureCarrierTrunk()->update(['name' => $account->name, ...$carrier]);
            }
            if ($profileId) {
                app(BillingCharges::class)->assignProfile($account, BillingProfile::findOrFail($profileId), $request->user());
            }

            return $account;
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => $account->is_vendor
            ? "Carrier {$account->code} created. Add its SIP trunks next."
            : "Customer {$account->code} created."]);

        return to_route('accounts.show', $account);
    }

    public function show(Account $account): Response
    {
        $account->load(['sellRateDeck:id,name', 'routingPlan:id,name']);

        return Inertia::render('accounts/Show', [
            'account' => [
                ...$account->only(['id', 'name', 'code', 'is_customer', 'is_vendor', 'currency', 'credit_limit',
                    'balance', 'vendor_balance', 'timezone', 'billing_email', 'noc_email', 'max_channels', 'burst_channels', 'max_cps', 'notes',
                    'dialing_scope', 'dialing_countries', 'intl_max_calls_hour', 'intl_max_spend_hour']),
                'status' => $account->status->value,
                'billing_type' => $account->billing_type->value,
                'available' => $account->availableFunds(),
                'available_now' => $account->availableFundsNow(),
                'intl_cap_usage' => $account->intlCapUsage(),
                'low_balance_threshold' => $account->low_balance_threshold,
                'low_balance_alerted_at' => $account->low_balance_alerted_at,
                'sell_rate_deck' => $account->sellRateDeck?->only(['id', 'name']),
                'routing_plan' => $account->routingPlan?->only(['id', 'name']),
                'dialing_country_names' => collect($account->dialing_countries ?? [])
                    ->map(fn ($code) => DialCountries::ALL[$code][0] ?? $code)->sort()->values(),
            ],
            'carrier' => $account->is_vendor ? $this->carrierShow($account) : null,
            'plan' => $account->is_customer && Billing::enabled() ? $this->planShow($account) : null,
            'ledger' => $account->ledgerEntries()->latest('id')->limit(50)
                ->get(['id', 'type', 'amount', 'balance_after', 'description', 'created_at', 'effective_at']),
            'blockedNumbers' => $account->is_customer
                ? $account->blockedNumbers()->orderBy('number')->get(['id', 'number', 'direction', 'reason', 'created_at'])
                : [],
            'blockedDirections' => BlockedNumber::DIRECTIONS,
            'portalUsers' => $account->is_customer
                ? User::query()->where('account_id', $account->id)->orderBy('name')->get(['id', 'name', 'email', 'created_at'])
                : [],
            'timezones' => $account->is_vendor ? timezone_identifiers_list() : [],
            'vendorLedger' => $account->is_vendor
                ? $account->vendorLedgerEntries()->latest('id')->limit(50)->get(['id', 'type', 'amount', 'balance_after', 'description', 'effective_at'])
                : [],
            'vendorInvoices' => $account->is_vendor
                ? $account->vendorInvoices()->orderByDesc('period_start')->limit(24)
                    ->get(['id', 'reference', 'period_start', 'period_end', 'timezone', 'amount', 'our_amount', 'status'])
                    ->map(fn ($i) => [...$i->toArray(), 'difference' => $i->difference()])
                : [],
            'invoices' => $account->is_customer
                ? Invoice::query()->where('account_id', $account->id)->orderByDesc('period_start')->orderByDesc('id')->limit(24)
                    ->get(['id', 'number', 'status', 'period_start', 'period_end', 'timezone', 'currency', 'usage_total', 'amount_due'])
                : [],
        ]);
    }

    /** The carrier page: its settings and SIP trunks. */
    private function carrierShow(Account $account): array
    {
        $trunk = $account->carrierTrunk?->load('rateDeck:id,name,currency');
        $gateways = $trunk ? $trunk->gateways()->orderBy('priority')->orderBy('id')->get() : collect();

        return [
            'trunk_id' => $trunk?->id,
            'rate_deck' => $trunk?->rateDeck?->only(['id', 'name', 'currency']),
            'max_inbound' => $trunk?->max_inbound,
            'max_outbound' => $trunk?->max_channels,
            'max_total' => $trunk?->max_total,
            'divert_at_pct' => $trunk?->divert_at_pct ?? 85,
            'resume_below_pct' => $trunk?->resume_below_pct ?? 50,
            'diverting' => $trunk && $trunk->max_total !== null && DB::table('carrier_overflows')
                ->where('account_id', $account->id)->where('direction', 'out')->where('active', true)->exists(),
            'outbound_cps' => $trunk?->max_cps,
            'codecs' => array_map(fn ($c) => Endpoint::CODECS[$c] ?? $c, $trunk?->codecs ?? []),
            'tech_prefix' => $trunk?->tech_prefix ?? '',
            'strip_digits' => $trunk?->strip_digits ?? 0,
            'routes_count' => $trunk ? $trunk->routes()->count() : 0,
            'sip_trunks' => $gateways->map(fn ($g) => [
                ...$g->only(['id', 'label', 'name', 'host', 'port', 'username', 'from_user', 'from_domain', 'outbound_proxy',
                    'send_rpid', 'send_pai', 'register', 'enabled', 'priority', 'weight', 'source_port']),
                'transport' => $g->transport->value,
                'has_password' => $g->getRawOriginal('password') !== null,
            ])->values(),
            // In the order they're checked: the longest cut first.
            'rules' => $trunk ? $trunk->carrierRules()->orderByRaw('length(cut_digits) desc, id')
                ->get(['id', 'enabled', 'name', 'cut_digits', 'add_digits', 'min_length', 'max_length']) : [],
            'transports' => Transport::values(),
            'ports' => self::sipPorts(),
        ];
    }

    public function edit(Account $account): Response
    {
        return Inertia::render('accounts/Edit', [
            ...$this->formOptions(),
            'account' => [
                ...$account->only(['id', 'name', 'code', 'is_customer', 'is_vendor', 'currency', 'credit_limit', 'low_balance_threshold',
                    'timezone', 'billing_email', 'noc_email', 'sell_rate_deck_id', 'routing_plan_id', 'tax_region',
                    'max_channels', 'burst_channels', 'max_cps', 'notes', 'dialing_scope', 'dialing_countries', 'intl_max_calls_hour', 'intl_max_spend_hour',
                    'stir_attest', 'stir_verify']),
                'status' => $account->status->value,
                'billing_type' => $account->billing_type->value,
                ...($account->is_vendor ? self::carrierValues($account) : []),
            ],
        ]);
    }

    /** A carrier's settings for the form (kept on its routing record). */
    private static function carrierValues(Account $account): array
    {
        $t = $account->carrierTrunk;

        return [
            'carrier_rate_deck_id' => $t?->rate_deck_id,
            'max_inbound' => $t?->max_inbound,
            'max_outbound' => $t?->max_channels,
            'max_total' => $t?->max_total,
            'divert_at_pct' => $t?->divert_at_pct ?? 85,
            'resume_below_pct' => $t?->resume_below_pct ?? 50,
            'outbound_cps' => $t?->max_cps,
            'codecs' => $t?->codecs ?? ['PCMU', 'PCMA'],
            'tech_prefix' => $t?->tech_prefix ?? '',
            'strip_digits' => $t?->strip_digits ?? 0,
        ];
    }

    /** A carrier's routing record is routing: refuse a change from a role that can't edit routing. */
    private function checkCarrierAccess(Request $request, Account $account): void
    {
        $user = $request->user();
        if ($user->adminAccess(AdminAreas::ROUTING) === AdminRole::WRITE) {
            return;
        }
        $current = self::carrierValues($account);
        $errors = [];
        foreach ($current as $field => $value) {
            if ($request->has($field) && ! AccountRequest::same($request->input($field), $value)) {
                $errors[$field] = "Your access level ({$user->adminRole()->label()}) can't change this: it needs routing access.";
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** Validates a carrier's settings; returns the routing record's columns. */
    private function carrierSettings(Request $request): array
    {
        $request->merge(['tech_prefix' => trim((string) $request->input('tech_prefix'))]);
        $request->merge(Trunk::lineDefaults($request));
        $data = $request->validate([
            'carrier_rate_deck_id' => ['nullable', 'integer', Rule::exists('rate_decks', 'id')->where('kind', 'carrier')],
            'max_inbound' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'max_outbound' => ['nullable', 'integer', 'min:1', 'max:100000'],
            ...Trunk::LINE_RULES,
            'outbound_cps' => ['nullable', 'numeric', 'min:0.1', 'max:10000'],
            'codecs' => ['required', 'array', 'min:1'],
            'codecs.*' => ['string', Rule::in(array_keys(Endpoint::CODECS))],
            'tech_prefix' => ['nullable', 'string', 'max:16', 'regex:/^[0-9#*]*$/'],
            'strip_digits' => ['nullable', 'integer', 'min:0', 'max:15'],
        ], [
            'carrier_rate_deck_id.exists' => 'Choose carrier rates (not a customer tariff).',
            'codecs.required' => 'Choose at least one codec.',
            ...Trunk::LINE_MESSAGES,
        ]);

        return [
            'rate_deck_id' => $data['carrier_rate_deck_id'] ?? null,
            'max_inbound' => $data['max_inbound'] ?? null,
            'max_channels' => $data['max_outbound'] ?? null,
            'max_total' => $data['max_total'] ?? null,
            'divert_at_pct' => $data['divert_at_pct'],
            'resume_below_pct' => $data['resume_below_pct'],
            'max_cps' => $data['outbound_cps'] ?? null,
            // Offered in this order (PCMU first).
            'codecs' => array_values(array_intersect(array_keys(Endpoint::CODECS), $data['codecs'])),
            'tech_prefix' => $data['tech_prefix'] ?? '',
            'strip_digits' => $data['strip_digits'] ?? 0,
        ];
    }

    public function update(AccountRequest $request, Account $account): RedirectResponse
    {
        $data = $request->validated();
        if ($data['is_vendor']) {
            $this->checkCarrierAccess($request, $account);
        }
        $carrier = $data['is_vendor'] ? $this->carrierSettings($request) : null;
        $profileChange = $data['is_customer'] && array_key_exists('billing_profile_id', $data)
            && (int) $data['billing_profile_id'] !== (int) $account->billing_profile_id;
        $profileId = $data['billing_profile_id'] ?? null;
        unset($data['billing_profile_id']);
        DB::transaction(function () use ($account, $data, $carrier, $profileChange, $profileId, $request) {
            $account->update($data);
            if ($carrier !== null) {
                $account->ensureCarrierTrunk()->update(['name' => $account->name, ...$carrier]);
            }
            if ($profileChange) {
                app(BillingCharges::class)->assignProfile($account, $profileId ? BillingProfile::findOrFail($profileId) : null, $request->user());
            }
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Account updated.']);

        return to_route('accounts.show', $account);
    }

    /**
     * Route tester: what the routing engine would do with a call from this
     * customer to a number right now (the same function FreeSWITCH calls).
     * Nothing is reserved.
     */
    public function routeTest(Request $request, Account $account, Router $router): JsonResponse
    {
        $data = $request->validate(['number' => ['required', 'string', 'max:64', 'regex:/^[0-9+\s()\-*#]+$/']]);
        $result = $router->route($account, $data['number']);

        $trunks = Trunk::query()->with('account:id,code')->whereIn('id', array_column($result['attempts'], 'trunk_id'))
            ->get(['id', 'name', 'account_id'])->keyBy('id');
        foreach ($result['attempts'] as &$attempt) {
            $trunk = $trunks[$attempt['trunk_id']] ?? null;
            $attempt['trunk'] = $trunk ? "{$trunk->account->code} / {$trunk->name}" : "#{$attempt['trunk_id']}";
            $attempt['margin'] = $result['sell_rate'] !== null && $attempt['buy_rate'] !== null
                ? bcsub((string) $result['sell_rate'], (string) $attempt['buy_rate'], 6) : null;
        }

        return response()->json($result);
    }

    /** Billing plan section of a customer's page (Billing → Billing profiles). */
    private function planShow(Account $account): array
    {
        $profile = $account->billingProfile;

        return [
            'profile' => $profile ? [...$profile->only(['id', 'name', 'nanp_plan', 'nanp_minutes']), 'label' => $profile->planLabel()] : null,
            'included_used' => $profile?->nanp_plan === 'bundle' ? IncludedMinutes::usedThisMonth($account) : null,
            'charges' => $account->charges()->with('item')->get()->map(fn ($c) => [
                'id' => $c->id,
                'item' => $c->item->only(['id', 'name', 'unit', 'frequency']),
                'quantity' => (string) $c->quantity,
                'price' => $c->price === null ? null : (string) $c->price,
                'unit_price' => $c->unitPrice(),
                'total' => $c->total(),
                'from_profile' => $c->from_profile,
            ]),
            'monthly_total' => $account->charges()->with('item')->get()->filter(fn ($c) => $c->item->isMonthly())
                ->reduce(fn (string $t, $c) => bcadd($t, $c->total(), 6), '0'),
            'profiles' => BillingProfile::query()->orderBy('name')->get(['id', 'name']),
            'items' => BillingItem::query()->where('active', true)->orderBy('name')->get(['id', 'name', 'unit', 'price', 'frequency']),
            'tax' => $account->tax_region ? ['region' => TaxRegions::name($account->tax_region), 'summary' => Taxes::summary($account->tax_region)] : null,
            'recent' => BillingCharge::query()->where('account_id', $account->id)->latest('id')->limit(10)
                ->get(['id', 'kind', 'description', 'amount', 'effective_at']),
        ];
    }

    /** The switch's SIP ports a carrier SIP trunk can send calls from (gateways.source_port). */
    public static function sipPorts(): array
    {
        return ['carrier' => (int) config('softswitch.carrier_port'), 'pbx' => (int) config('softswitch.pbx_port')];
    }

    private function formOptions(): array
    {
        return [
            'options' => [
                'statuses' => AccountStatus::values(),
                'billingTypes' => BillingType::values(),
                'rateDecks' => RateDeck::query()->where('kind', 'tariff')->orderBy('name')->get(['id', 'name', 'currency']),
                'routingPlans' => RoutingPlan::query()->orderBy('name')->get(['id', 'name']),
                'timezones' => timezone_identifiers_list(),
                'currencies' => Currencies::options(),
                'carrierRates' => RateDeck::query()->where('kind', 'carrier')->orderBy('name')->get(['id', 'name', 'currency']),
                'codecs' => Endpoint::CODECS,
                'countries' => DialCountries::selectable(),
                'billingProfiles' => BillingProfile::query()->orderBy('name')->get(['id', 'name']),
                'taxRegions' => TaxRegions::options(),
                // Settings → STIR/SHAKEN: the customer fields only show while it's on.
                'stir' => StirShaken::enabled() ? ['signing' => StirShaken::canSign(), 'verifying' => StirShaken::canVerify()] : null,
            ],
        ];
    }
}
