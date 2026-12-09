<?php

namespace App\Models;

use App\Enums\AccountStatus;
use App\Enums\BillingType;
use App\Jobs\SyncSwitchConfig;
use Database\Factories\AccountFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;

/**
 * A company we exchange traffic with: a customer (sends us calls), a vendor
 * (we send calls to them), or both. `balance` is only ever changed through
 * App\Services\Ledger.
 */
#[Fillable([
    'name', 'code', 'is_customer', 'is_vendor', 'status', 'currency', 'billing_type',
    'credit_limit', 'low_balance_threshold', 'timezone', 'billing_email', 'noc_email', 'sell_rate_deck_id',
    'routing_plan_id', 'max_channels', 'burst_channels', 'max_cps', 'notes', 'dialing_scope', 'dialing_countries', 'billing_profile_id', 'tax_region',
    'intl_max_calls_hour', 'intl_max_spend_hour',
    'stir_attest', 'stir_verify',
])]
class Account extends Model
{
    /** @use HasFactory<AccountFactory> */
    use HasFactory;

    protected $attributes = [
        'balance' => 0,
        'vendor_balance' => 0,
    ];

    protected function casts(): array
    {
        return [
            'is_customer' => 'boolean',
            'is_vendor' => 'boolean',
            'status' => AccountStatus::class,
            'billing_type' => BillingType::class,
            'credit_limit' => 'decimal:4',
            'low_balance_threshold' => 'decimal:4',
            'low_balance_alerted_at' => 'datetime',
            'balance' => 'decimal:6',
            'vendor_balance' => 'decimal:6',
            'max_channels' => 'integer',
            'burst_channels' => 'integer',
            'max_cps' => 'decimal:2',
            'dialing_countries' => 'array',
            'intl_max_calls_hour' => 'integer',
            'intl_max_spend_hour' => 'decimal:4',
        ];
    }

    public function blockedNumbers(): HasMany
    {
        return $this->hasMany(BlockedNumber::class);
    }

    public function ips(): HasMany
    {
        return $this->hasMany(AccountIp::class);
    }

    public function pbxExtensions(): HasMany
    {
        return $this->hasMany(PbxExtension::class);
    }

    public function pbxIvrs(): HasMany
    {
        return $this->hasMany(PbxIvr::class);
    }

    /** Routing -> PBX/Devices: where this customer's calls are delivered. */
    public function endpoints(): HasMany
    {
        return $this->hasMany(Endpoint::class);
    }

    public function pbxDids(): HasMany
    {
        return $this->hasMany(PbxDid::class);
    }

    public function trunks(): HasMany
    {
        return $this->hasMany(Trunk::class);
    }

    /** A carrier's SIP trunks. */
    public function gateways(): HasManyThrough
    {
        return $this->hasManyThrough(Gateway::class, Trunk::class);
    }

    /** A carrier's routing record (carrier rates, limits, codecs, SIP trunks). */
    public function carrierTrunk(): HasOne
    {
        return $this->hasOne(Trunk::class)->oldestOfMany();
    }

    /** The carrier's routing record, made on first use. */
    public function ensureCarrierTrunk(): Trunk
    {
        if ($this->carrierTrunk === null) {
            $this->setRelation('carrierTrunk', $this->trunks()->create(['name' => $this->name, 'codecs' => ['PCMU', 'PCMA']]));
        }

        return $this->carrierTrunk;
    }

    public function sellRateDeck(): BelongsTo
    {
        return $this->belongsTo(RateDeck::class, 'sell_rate_deck_id');
    }

    public function billingProfile(): BelongsTo
    {
        return $this->belongsTo(BillingProfile::class);
    }

    /** What's on this customer's bill (Billing profiles and extra items). */
    public function charges(): HasMany
    {
        return $this->hasMany(AccountCharge::class)->orderBy('id');
    }

    public function routingPlan(): BelongsTo
    {
        return $this->belongsTo(RoutingPlan::class);
    }

    public function blockedPrefixes(): HasMany
    {
        return $this->hasMany(BlockedPrefix::class);
    }

    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class);
    }

    /** What we owe this account as a vendor (payables). */
    public function vendorLedgerEntries(): HasMany
    {
        return $this->hasMany(VendorLedgerEntry::class);
    }

    public function vendorInvoices(): HasMany
    {
        return $this->hasMany(VendorInvoice::class);
    }

    /**
     * Funds available for new calls: balance plus credit (postpaid credit or
     * prepaid overdraft allowance).
     */
    public function availableFunds(): string
    {
        return bcadd((string) $this->balance, (string) $this->credit_limit, 6);
    }

    /**
     * Funds the routing engine would see right now: balance + credit, less
     * calls in progress (reservations) and rated usage not yet posted. Mirrors
     * softswitch_route() in PostgreSQL.
     */
    public function availableFundsNow(): string
    {
        $reserved = (string) DB::table('active_calls')->where('account_id', $this->id)->sum('reserved');
        $unposted = (string) DB::table('cdrs')->where('customer_account_id', $this->id)->whereNull('posted_at')->whereNotNull('sell_cost')->sum('sell_cost');

        return bcsub(bcsub($this->availableFunds(), $reserved, 6), $unposted, 6);
    }

    public function scopeCustomers(Builder $query): void
    {
        $query->where('is_customer', true);
    }

    public function scopeVendors(Builder $query): void
    {
        $query->where('is_vendor', true);
    }

    protected static function booted(): void
    {
        // A customer's IPs leave the firewall when the account closes or stops being a customer.
        static::updated(function (Account $account) {
            if ($account->wasChanged(['status', 'is_customer'])) {
                SyncSwitchConfig::soon();
            }
        });
    }

    /**
     * The international fraud cap's last hour, counted as softswitch_route()
     * counts it (finished calls at their sell cost, calls still up at their
     * cost so far); null when the account has no cap.
     *
     * @return array{calls: int, spent: string}|null
     */
    public function intlCapUsage(): ?array
    {
        if ($this->intl_max_calls_hour === null && $this->intl_max_spend_hour === null) {
            return null;
        }
        $row = DB::selectOne(<<<'SQL'
            SELECT count(*) AS calls, coalesce(sum(coalesce(spent, connect_fee
                   + rate * least(greatest(extract(epoch FROM now() - started_at), 0), max_duration) / 60)), 0) AS spent
            FROM intl_cap_calls WHERE account_id = ? AND started_at > now() - interval '1 hour'
        SQL, [$this->id]);

        return ['calls' => (int) $row->calls, 'spent' => number_format((float) $row->spent, 4, '.', '')];
    }
}
