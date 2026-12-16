<?php

namespace App\Models;

use App\Support\AdminAreas;
use App\Support\AdminRole;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * A REST API bearer token ("ss_" + 48 random characters). Only its SHA-256
 * hash is stored.
 */
#[Hidden(['token_hash'])]
#[Fillable(['name', 'token_hash', 'token_prefix', 'abilities', 'user_id', 'account_id', 'last_used_at', 'last_used_ip', 'expires_at', 'revoked_at'])]
class ApiToken extends Model
{
    /** Everything an admin token can be granted. */
    public const ABILITIES = [
        'accounts:read' => 'Read accounts, IPs and balances',
        'accounts:write' => 'Create and change accounts and IPs, record payments',
        'rates:read' => 'Read rate decks and rates',
        'rates:write' => 'Create rate decks and import rates',
        'routing:read' => 'Read trunks, gateways and LCR groups; test routes',
        'routing:write' => 'Change trunks, gateways and LCR groups',
        'cdrs:read' => 'Read call records',
        'billing:read' => 'Read invoices',
        'alerts:read' => 'Read fraud and operational alerts',
        'metrics:read' => 'Read server metrics (Prometheus format, for Grafana)',
    ];

    /** A token scoped to one customer account can only have these. */
    public const CUSTOMER_ABILITIES = ['accounts:read', 'cdrs:read', 'billing:read'];

    /** Ability => [admin area, access level] the creating user must still hold. */
    private const ABILITY_AREAS = [
        'accounts:read' => [AdminAreas::ACCOUNTS, AdminRole::READ],
        'accounts:write' => [AdminAreas::ACCOUNTS, AdminRole::WRITE],
        'rates:read' => [AdminAreas::ROUTING, AdminRole::READ],
        'rates:write' => [AdminAreas::ROUTING, AdminRole::WRITE],
        'routing:read' => [AdminAreas::ROUTING, AdminRole::READ],
        'routing:write' => [AdminAreas::ROUTING, AdminRole::WRITE],
        'cdrs:read' => [AdminAreas::MONITORING, AdminRole::READ],
        'billing:read' => [AdminAreas::BILLING, AdminRole::READ],
        'alerts:read' => [AdminAreas::MONITORING, AdminRole::READ],
        'metrics:read' => [AdminAreas::MONITORING, AdminRole::READ],
    ];

    protected function casts(): array
    {
        return [
            'abilities' => 'array',
            'last_used_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * Create a token. Returns [model, plaintext]; the plaintext can't be recovered later.
     *
     * @param  list<string>  $abilities
     * @return array{0: self, 1: string}
     */
    public static function issue(string $name, array $abilities, ?User $user = null, ?Account $account = null, ?DateTimeInterface $expiresAt = null): array
    {
        $allowed = $account ? self::CUSTOMER_ABILITIES : array_keys(self::ABILITIES);
        $unknown = array_diff($abilities, $allowed);
        if ($unknown !== [] || $abilities === []) {
            throw new InvalidArgumentException($abilities === [] ? 'Choose at least one ability.' : 'Not allowed: '.implode(', ', $unknown));
        }

        $plain = 'ss_'.Str::random(48);
        $token = self::create([
            'name' => $name,
            'token_hash' => hash('sha256', $plain),
            'token_prefix' => substr($plain, 0, 10),
            'abilities' => array_values(array_unique($abilities)),
            'user_id' => $user?->id,
            'account_id' => $account?->id,
            'expires_at' => $expiresAt,
        ]);

        return [$token, $plain];
    }

    public static function findByPlaintext(string $plain): ?self
    {
        if (! str_starts_with($plain, 'ss_') || strlen($plain) !== 51) {
            return null;
        }

        return self::query()->where('token_hash', hash('sha256', $plain))->first();
    }

    public function usable(): bool
    {
        return $this->revoked_at === null && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    public function can(string $ability): bool
    {
        return in_array($ability, $this->abilities ?? [], true);
    }

    /**
     * Does the user who made this token still hold the access it was given? A
     * token outlives nothing: remove or demote its creator and it stops working.
     * A customer's own portal token only needs its creator to still belong to
     * that customer.
     */
    public function creatorHolds(string $area, string $level): bool
    {
        $user = $this->user;
        if (! $user) {
            return false;
        }
        if (! $user->isAdmin()) {
            return $this->account_id !== null && $user->account_id === $this->account_id;
        }
        $access = $user->adminAccess($area);

        return $level === AdminRole::WRITE ? $access === AdminRole::WRITE : $access !== null;
    }

    /** Does the creator still hold the access this ability stands for? */
    public function creatorMayUse(string $ability): bool
    {
        [$area, $level] = self::ABILITY_AREAS[$ability] ?? [AdminAreas::SETTINGS, AdminRole::WRITE];

        return $this->creatorHolds($area, $level);
    }
}
