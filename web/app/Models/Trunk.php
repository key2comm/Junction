<?php

namespace App\Models;

use App\Jobs\SyncSwitchConfig;
use Database\Factories\TrunkFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A carrier's routing record (one per carrier, edited on the carrier form):
 * carrier rates, inbound/outbound concurrent calls (max_inbound / max_channels),
 * bi-directional lines (max_total: in and out together, less inbound_reserve
 * lines kept for calls in before calls out move to the next carrier), codecs and number format, plus its SIP trunks (gateways). Not shown as a
 * separate thing in the UI.
 */
#[Fillable(['account_id', 'name', 'rate_deck_id', 'enabled', 'max_channels', 'max_inbound', 'max_total', 'inbound_reserve', 'codecs', 'max_cps', 'tech_prefix', 'strip_digits'])]
class Trunk extends Model
{
    /** @use HasFactory<TrunkFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'max_channels' => 'integer',
            'max_inbound' => 'integer',
            'max_total' => 'integer',
            'inbound_reserve' => 'integer',
            'codecs' => 'array',
            'max_cps' => 'decimal:2',
            'strip_digits' => 'integer',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function rateDeck(): BelongsTo
    {
        return $this->belongsTo(RateDeck::class);
    }

    public function gateways(): HasMany
    {
        return $this->hasMany(Gateway::class);
    }

    public function routes(): HasMany
    {
        return $this->hasMany(RoutingPlanRoute::class);
    }

    public function carrierRules(): HasMany
    {
        return $this->hasMany(CarrierRule::class);
    }

    /**
     * The number as sent to this vendor, as softswitch_route() makes it: the
     * matching carrier rule with the longest cut, or else strip leading
     * digits; then the tech prefix in front.
     */
    public function formatNumber(string $number): string
    {
        // The longest cut, then the oldest rule (as softswitch_route() orders them).
        $rule = $this->carrierRules->filter(fn (CarrierRule $r) => $r->matches($number))
            ->sort(fn (CarrierRule $a, CarrierRule $b) => [strlen($b->cut_digits), $a->id] <=> [strlen($a->cut_digits), $b->id])
            ->first();

        return $this->tech_prefix.($rule ? $rule->apply($number) : substr($number, $this->strip_digits));
    }

    protected static function booted(): void
    {
        // Gateways and the firewall allowlist follow the database.
        static::saved(fn () => SyncSwitchConfig::soon());
        static::deleted(fn () => SyncSwitchConfig::soon());
    }
}
