<?php

namespace App\Services;

use App\Console\Commands\SelfTest;
use App\Enums\AccountStatus;
use App\Mail\AlertMail;
use App\Jobs\ApplyFirewallPolicy;
use App\Models\Account;
use App\Models\Alert;
use App\Models\FirewallEntry;
use App\Support\IpNet;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Evaluates the alert rules (every minute) against recent call records.
 * Each finding is upserted by its dedupe key: new problems are opened (and
 * emailed once and posted to the alert channels, and may suspend the customer); continuing ones are refreshed;
 * operational problems that cleared are resolved automatically. Fraud alerts
 * stay until an admin acknowledges or resolves them.
 */
class AlertEngine
{
    public const RULES = [
        'spend_spike' => ['label' => 'Spend spike', 'kind' => 'fraud', 'severity' => 'critical',
            'help' => "A customer's spend in the last hour is over {multiplier}× their average hourly spend of the previous 7 days, and at least {min_amount}."],
        'new_destinations' => ['label' => 'New destinations', 'kind' => 'fraud', 'severity' => 'critical',
            'help' => 'A customer with history calls {count} or more destination prefixes in an hour that they never called in the previous 30 days.'],
        'high_cost_burst' => ['label' => 'High-cost burst', 'kind' => 'fraud', 'severity' => 'critical',
            'help' => '{count} or more calls in 15 minutes to destinations selling at {rate}/min or more.'],
        'intl_cap_reached' => ['label' => 'International cap reached', 'kind' => 'fraud', 'severity' => 'critical',
            'help' => "{count} or more of a customer's calls refused within {minutes} minutes because they reached their international calls or spend per hour (Accounts → Dialing rules)."],
        'short_call_pattern' => ['label' => 'Short-call pattern', 'kind' => 'fraud', 'severity' => 'warning',
            'help' => '{count} or more answered calls of {max_seconds} seconds or less to the same number within an hour.'],
        // Security: an address that isn't a customer keeps making calls the switch refuses. It is banned (Settings → Firewall) and listed here.
        'sip_scanning' => ['label' => 'SIP scanning', 'kind' => 'fraud', 'severity' => 'warning',
            'help' => 'An address that is not a customer made {count} or more calls in {minutes} minutes that were refused (no customer matches it). It is banned for {ban_days} days and labelled SIP Scanning-AUTO in Settings → Firewall.'],
        'vendor_asr_low' => ['label' => 'Carrier ASR low', 'kind' => 'operational', 'severity' => 'warning',
            'help' => "A trunk's answer rate over the last hour is below {asr}% (with at least {min_attempts} attempts)."],
        'vendor_pdd_high' => ['label' => 'Carrier PDD high', 'kind' => 'operational', 'severity' => 'warning',
            'help' => "A trunk's average post-dial delay over the last hour is above {pdd_ms} ms (with at least {min_attempts} measured attempts)."],
        'carrier_lines_full' => ['label' => 'Carrier lines full', 'kind' => 'operational', 'severity' => 'warning',
            'help' => "A carrier's bi-directional lines (in + out together) reached the point where new calls out are diverted to other carriers, even at a loss (e.g. 85% in use); it resolves once they're back under the resume point (e.g. 50%). Also when calls in were refused, all lines in use, within the last {minutes} minutes."],
        'gateway_failing' => ['label' => 'Gateway failing', 'kind' => 'operational', 'severity' => 'critical',
            'help' => "A gateway's last {attempts} attempts (within the last hour) all failed."],
        // Calls the switch refused, per customer: usually a missing rate or a dialing rule to fix.
        'destination_not_allowed' => ['label' => 'Calls refused: destination not allowed', 'kind' => 'operational', 'severity' => 'warning',
            'help' => "{count} or more of a customer's calls refused with 403 destination_not_allowed (the number is outside the customer's dialing rules) within {minutes} minutes."],
        'no_sell_rate' => ['label' => 'Calls refused: no sell rate', 'kind' => 'operational', 'severity' => 'warning',
            'help' => "{count} or more of a customer's calls refused with 503 no_sell_rate (their tariff has no rate for the number) within {minutes} minutes."],
        'ha_backup' => ['label' => 'Backup server not in sync', 'kind' => 'operational', 'severity' => 'critical',
            'help' => 'High availability: the backup server is disconnected, or more than {max_lag_minutes} minutes behind. (Only on a main server with a backup set up.)'],
        // Server health (SystemHealth; shown on Settings → System health).
        'freeswitch_down' => ['label' => 'FreeSWITCH down', 'kind' => 'operational', 'severity' => 'critical',
            'help' => 'FreeSWITCH has not answered for {minutes} minutes, or one of its SIP profiles is not running.'],
        'edge_down' => ['label' => 'SIP edge (Kamailio) down', 'kind' => 'operational', 'severity' => 'critical',
            'help' => 'Kamailio, which carriers send their calls to, has not answered on the carrier port for {minutes} minutes. (Only when Kamailio is in use.)'],
        'node_down' => ['label' => 'Media node down', 'kind' => 'operational', 'severity' => 'critical',
            'help' => "A media node's FreeSWITCH has not answered for {minutes} minutes, or its carrier SIP profile is not running. (Only with media nodes.)"],
        'disk_space' => ['label' => 'Disk almost full', 'kind' => 'operational', 'severity' => 'critical',
            'help' => "The server's disk is {percent}% full or more."],
        'capture_paused' => ['label' => 'SIP capture paused', 'kind' => 'operational', 'severity' => 'warning',
            'help' => 'The SIP capture (per-call PCAPs) stopped itself because the disk is nearly full. It starts again once there is room.'],
        'queue_stuck' => ['label' => 'Background jobs stuck', 'kind' => 'operational', 'severity' => 'critical',
            'help' => 'A background job (certificates, firewall, imports, emails) has waited {minutes} minutes or more: the queue worker is not running or is stuck.'],
        'cdr_not_saved' => ['label' => 'Call records not saved', 'kind' => 'operational', 'severity' => 'critical',
            'help' => 'FreeSWITCH could not hand call records to the app for {minutes} minutes or more (they wait in its xml_cdr folder).'],
        'backup_missed' => ['label' => 'Backup missed', 'kind' => 'operational', 'severity' => 'critical',
            'help' => 'The last backup failed, or there has been no backup for {hours} hours. (Only while nightly backups are on.)'],
        'certificate_expiring' => ['label' => 'Certificate expiring', 'kind' => 'operational', 'severity' => 'warning',
            'help' => 'The SSL certificate expires in fewer than {days} days (Let\'s Encrypt certificates renew 30 days ahead, so this means renewal is failing).'],
        'cdr_months_missing' => ['label' => 'Call record months missing', 'kind' => 'operational', 'severity' => 'warning',
            'help' => "Next month's call record table hasn't been made (calls are still saved; this means the nightly job is failing)."],
    ];

    /** Server health rules: their findings come from SystemHealth::checks(). */
    public const HEALTH_RULES = ['freeswitch_down', 'edge_down', 'node_down', 'disk_space', 'capture_paused', 'queue_stuck', 'cdr_not_saved', 'backup_missed', 'certificate_expiring', 'cdr_months_missing'];

    /** @var list<array<string, mixed>>|null this run's health checks */
    private ?array $health = null;

    /** @return array{opened: int, updated: int, resolved: int} */
    public function run(): array
    {
        $rules = DB::table('alert_rules')->where('enabled', true)->get()->keyBy('type');
        $counts = ['opened' => 0, 'updated' => 0, 'resolved' => 0];

        foreach (self::RULES as $type => $meta) {
            $rule = $rules[$type] ?? null;
            if (! $rule) {
                continue;
            }
            $params = json_decode($rule->params, true) ?: [];
            try {
                $findings = in_array($type, self::HEALTH_RULES, true)
                    ? $this->healthFindings($type)
                    : $this->{'check'.str_replace('_', '', ucwords($type, '_'))}($params);
            } catch (Throwable $e) {
                Log::error("Alert rule {$type} failed", ['error' => $e->getMessage()]);

                continue;
            }
            // No reading to judge by (e.g. FreeSWITCH's state isn't known): leave its alerts as they are.
            if ($findings === null) {
                continue;
            }

            $seen = [];
            foreach ($findings as $f) {
                // A title quoting an error message can run long; the column holds 255.
                $f['title'] = Str::limit((string) $f['title'], 250);
                $seen[] = $f['key'];
                $live = Alert::query()->where('key', $f['key'])->whereIn('status', ['open', 'acknowledged'])->first();
                if ($live) {
                    $live->update(['details' => $f['details'], 'title' => $f['title'], 'last_seen_at' => now()]);
                    $counts['updated']++;

                    continue;
                }
                $alert = Alert::create([...$f, 'type' => $type, 'severity' => $meta['severity'], 'status' => 'open',
                    'opened_at' => now(), 'last_seen_at' => now()]);
                $counts['opened']++;

                if ($meta['kind'] === 'fraud' && $rule->auto_suspend && $alert->account_id) {
                    $this->suspend($alert);
                }
                $this->email($alert);
                AlertNotifier::dispatch($alert, 'opened');
            }

            // Operational problems that are no longer happening resolve themselves.
            if ($meta['kind'] === 'operational') {
                foreach (Alert::query()->where('type', $type)->where('status', 'open')->whereNotIn('key', $seen)->get() as $gone) {
                    $gone->update(['status' => 'resolved', 'resolved_at' => now()]);
                    AlertNotifier::dispatch($gone, 'resolved');
                    $counts['resolved']++;
                }
            }
        }

        return $counts;
    }

    private function suspend(Alert $alert): void
    {
        $account = Account::query()->find($alert->account_id);
        if ($account && $account->status === AccountStatus::Active) {
            $account->update(['status' => AccountStatus::Suspended]);
            $alert->update(['action_taken' => 'Customer suspended automatically']);
        }
    }

    private function email(Alert $alert): void
    {
        if (! MailSettings::fresh() || ! ($to = MailSettings::adminAddress())) {
            return;
        }
        try {
            Mail::to($to)->send(new AlertMail($alert->fresh(['account', 'trunk', 'gateway'])));
            $alert->update(['emailed_at' => now()]);
        } catch (Throwable $e) {
            Log::warning('Alert email failed', ['alert' => $alert->id, 'error' => $e->getMessage()]);
        }
    }

    /** Accounts excluded from rules (the built-in self-test). */
    private function excluded(): array
    {
        return DB::table('accounts')->whereIn('code', [SelfTest::CUSTOMER, SelfTest::VENDOR])->pluck('id')->all() ?: [0];
    }

    private function code(int $accountId): string
    {
        return (string) DB::table('accounts')->where('id', $accountId)->value('code');
    }

    // --- fraud rules (customers) ---

    private function checkSpendSpike(array $p): array
    {
        $min = (float) ($p['min_amount'] ?? 50);
        $multiplier = (float) ($p['multiplier'] ?? 5);
        $recent = DB::table('cdrs')->where('started_at', '>=', now()->subHour())->whereNotNull('sell_cost')
            ->whereNotIn('customer_account_id', $this->excluded())->whereNotNull('customer_account_id')
            ->groupBy('customer_account_id')->havingRaw('sum(sell_cost) >= ?', [$min])
            ->selectRaw('customer_account_id AS id, sum(sell_cost) AS spend')->get();

        $out = [];
        foreach ($recent as $r) {
            $baseline = (float) DB::table('cdrs')->where('customer_account_id', $r->id)
                ->where('started_at', '>=', now()->subDays(7)->subHour())->where('started_at', '<', now()->subHour())
                ->sum('sell_cost') / (7 * 24);
            if ((float) $r->spend > $multiplier * $baseline) {
                $out[] = ['key' => "spend_spike:{$r->id}", 'account_id' => $r->id,
                    'title' => sprintf('%s spent %.2f in the last hour (usual: %.2f/hour)', $this->code($r->id), $r->spend, $baseline),
                    'details' => ['last_hour' => round((float) $r->spend, 4), 'hourly_average_7d' => round($baseline, 4)]];
            }
        }

        return $out;
    }

    private function checkNewDestinations(array $p): array
    {
        $rows = DB::select(<<<'SQL'
            WITH recent AS (
                SELECT customer_account_id AS a, coalesce(sell_prefix, left(destination, 4)) AS p
                FROM cdrs
                WHERE started_at >= now() - interval '1 hour' AND customer_account_id IS NOT NULL AND destination IS NOT NULL
                  AND customer_account_id <> ALL (?::bigint[])
                GROUP BY 1, 2
            )
            SELECT r.a AS id, count(*) AS n, (array_agg(r.p ORDER BY r.p))[1:20] AS prefixes
            FROM recent r
            WHERE NOT EXISTS (
                SELECT 1 FROM cdrs c
                WHERE c.customer_account_id = r.a AND coalesce(c.sell_prefix, left(c.destination, 4)) = r.p
                  AND c.started_at >= now() - interval '30 days' AND c.started_at < now() - interval '1 hour'
            )
            AND EXISTS (SELECT 1 FROM cdrs h WHERE h.customer_account_id = r.a AND h.started_at < now() - interval '1 hour'
                        AND h.started_at >= now() - interval '30 days')
            GROUP BY r.a
            HAVING count(*) >= ?
        SQL, ['{'.implode(',', $this->excluded()).'}', (int) ($p['count'] ?? 10)]);

        return array_map(fn ($r) => ['key' => "new_destinations:{$r->id}", 'account_id' => $r->id,
            'title' => "{$this->code($r->id)} called {$r->n} never-before-called destinations in the last hour",
            'details' => ['count' => (int) $r->n, 'prefixes' => array_values(array_filter(explode(',', trim((string) $r->prefixes, '{}'))))]], $rows);
    }

    private function checkHighCostBurst(array $p): array
    {
        $rows = DB::table('cdrs')->where('started_at', '>=', now()->subMinutes(15))->where('sell_rate', '>=', (float) ($p['rate'] ?? 1))
            ->whereNotNull('customer_account_id')->whereNotIn('customer_account_id', $this->excluded())
            ->groupBy('customer_account_id')->havingRaw('count(*) >= ?', [(int) ($p['count'] ?? 20)])
            ->selectRaw('customer_account_id AS id, count(*) AS n, max(sell_rate) AS top_rate')->get();

        return $rows->map(fn ($r) => ['key' => "high_cost_burst:{$r->id}", 'account_id' => $r->id,
            'title' => "{$this->code($r->id)} made {$r->n} calls to high-cost destinations in 15 minutes",
            'details' => ['calls' => (int) $r->n, 'highest_rate' => $r->top_rate]])->all();
    }

    /**
     * Addresses that aren't customers (or carriers, or devices) but keep trying to call: the calls are refused
     * as "unknown_customer". Each one is put on the firewall blacklist, and an alert says who and how.
     */
    private function checkSipScanning(array $p): array
    {
        $minutes = max(1, (int) ($p['minutes'] ?? 15));
        $days = max(1, (int) ($p['ban_days'] ?? 7));
        $rows = DB::select(<<<'SQL'
            SELECT source_ip::text AS ip, count(*) AS n, max(started_at) AS last_at,
                   (array_agg(DISTINCT user_agent) FILTER (WHERE user_agent IS NOT NULL))[1:3] AS agents,
                   (array_agg(DISTINCT callee))[1:10] AS numbers
            FROM cdrs
            WHERE started_at >= now() - make_interval(mins => ?) AND hangup_cause = 'unknown_customer'
              AND customer_account_id IS NULL AND answered_at IS NULL AND source_ip IS NOT NULL
            GROUP BY source_ip
            HAVING count(*) >= ?
        SQL, [$minutes, max(1, (int) ($p['count'] ?? 3))]);
        if ($rows === []) {
            return [];
        }
        try {
            $peers = app(FirewallSync::class)->allowlist(); // customers' and carriers' addresses
        } catch (Throwable) {
            $peers = [];
        }

        $findings = [];
        foreach ($rows as $r) {
            $ip = preg_replace('#/\d+$#', '', $r->ip);
            // Never a trusted, private or customer/carrier address: a misconfigured customer is fixed on its account, not banned.
            if (FirewallPolicy::isTrusted($ip) || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false
                || IpNet::inAny($ip, array_filter(array_map(fn ($n) => IpNet::normalize($n), $peers)))) {
                continue;
            }
            $until = $this->banScanner($ip, $days);
            $agents = array_values(array_filter(explode(',', trim((string) $r->agents, '{}')), fn ($a) => $a !== 'NULL'));
            $agent = isset($agents[0]) ? trim($agents[0], '"') : null;
            $findings[] = ['key' => "sip_scanning:{$ip}",
                'title' => sprintf('IP %s%s tried %d calls in %d minutes and failed: %s', $ip, $agent ? " with header User-Agent: {$agent}" : '', $r->n, $minutes,
                    $until ? "banned until {$until->format('Y-m-d H:i')} UTC (SIP Scanning-AUTO)" : 'already on the blacklist'),
                'details' => ['ip' => $ip, 'user_agent' => $agent, 'calls' => (int) $r->n, 'numbers' => array_values(array_filter(explode(',', trim((string) $r->numbers, '{}')))),
                    'last_call_at' => (string) $r->last_at, 'banned_until' => $until?->toIso8601String()]];
        }

        return $findings;
    }

    /** Blacklist an address as SIP Scanning-AUTO; null when it already is on the list. */
    private function banScanner(string $ip, int $days): ?\Carbon\CarbonImmutable
    {
        if (FirewallEntry::query()->where('list', 'block')->where('value', $ip)->exists()) {
            return null;
        }
        $until = now()->addDays($days)->toImmutable();
        // The whitelist and the blacklist can't overlap (the firewall page refuses it too).
        foreach (FirewallEntry::query()->where('list', 'allow')->get() as $allowed) {
            if (IpNet::inAny($ip, $allowed->nets())) {
                return null;
            }
        }
        FirewallEntry::create(['list' => 'block', 'value' => $ip, 'reason' => 'SIP Scanning-AUTO', 'expires_at' => $until]);
        FirewallPolicy::forgetTrusted();
        ApplyFirewallPolicy::dispatch();

        return $until;
    }

    private function checkShortCallPattern(array $p): array
    {
        $rows = DB::table('cdrs')->where('started_at', '>=', now()->subHour())->whereNotNull('answered_at')
            ->where('billsec', '<=', (int) ($p['max_seconds'] ?? 10))->whereNotNull('customer_account_id')
            ->whereNotIn('customer_account_id', $this->excluded())
            ->groupBy('customer_account_id', 'destination')->havingRaw('count(*) >= ?', [(int) ($p['count'] ?? 30)])
            ->selectRaw('customer_account_id AS id, destination, count(*) AS n')->get();

        return $rows->map(fn ($r) => ['key' => "short_call_pattern:{$r->id}:{$r->destination}", 'account_id' => $r->id,
            'title' => "{$this->code($r->id)}: {$r->n} very short answered calls to {$r->destination} in an hour",
            'details' => ['destination' => $r->destination, 'calls' => (int) $r->n]])->all();
    }

    // --- calls refused by routing (customers) ---

    private function checkDestinationNotAllowed(array $p): array
    {
        return $this->refused('destination_not_allowed', 403, $p);
    }

    private function checkNoSellRate(array $p): array
    {
        return $this->refused('no_sell_rate', 503, $p);
    }

    private function checkIntlCapReached(array $p): array
    {
        return $this->refused(['intl_call_cap', 'intl_spend_cap'], 403, $p, 'intl_cap_reached');
    }

    /**
     * Customers with calls refused for $reason (or any of them) in the last
     * {minutes}: one alert each, listing the numbers.
     *
     * @param  string|list<string>  $reason
     */
    private function refused(string|array $reason, int $sip, array $p, ?string $type = null): array
    {
        $reasons = (array) $reason;
        $type ??= $reasons[0];
        $minutes = max(1, (int) ($p['minutes'] ?? 15));
        $rows = DB::select(<<<'SQL'
            SELECT customer_account_id AS id, count(*) AS n, max(started_at) AS last_at,
                   (array_agg(DISTINCT coalesce(destination, callee)))[1:10] AS numbers, count(DISTINCT coalesce(destination, callee)) AS distinct_numbers,
                   (array_agg(DISTINCT hangup_cause))[1] AS reason
            FROM cdrs
            WHERE started_at >= now() - make_interval(mins => ?) AND hangup_cause = ANY (?::text[]) AND customer_account_id IS NOT NULL
              AND customer_account_id <> ALL (?::bigint[])
            GROUP BY customer_account_id
            HAVING count(*) >= ?
        SQL, [$minutes, '{'.implode(',', $reasons).'}', '{'.implode(',', $this->excluded()).'}', max(1, (int) ($p['count'] ?? 1))]);

        return array_map(fn ($r) => ['key' => "{$type}:{$r->id}", 'account_id' => $r->id,
            'title' => sprintf('%s: %d call(s) refused with %d %s in the last %d minutes', $this->code($r->id), $r->n, $sip, $r->reason, $minutes),
            'details' => [
                'reason' => Router::REASONS[$r->reason] ?? $r->reason,
                'calls' => (int) $r->n,
                'numbers' => array_values(array_filter(explode(',', trim((string) $r->numbers, '{}')))),
                'distinct_numbers' => (int) $r->distinct_numbers,
                'last_call_at' => (string) $r->last_at,
            ]], $rows);
    }

    // --- operational rules (vendors) ---

    private function trunkStats(): Collection
    {
        return DB::table('cdr_attempts as a')->join('trunks as t', 't.id', '=', 'a.trunk_id')
            ->where('a.started_at', '>=', now()->subHour())->whereNotIn('t.account_id', $this->excluded())
            ->groupBy('a.trunk_id', 't.account_id', 't.name')
            ->selectRaw('a.trunk_id, t.account_id, t.name, count(*) AS attempts, count(a.answered_at) AS answered,
                         avg(a.pdd_ms) AS pdd, count(a.pdd_ms) AS pdd_n')->get();
    }

    private function checkVendorAsrLow(array $p): array
    {
        $asr = (float) ($p['asr'] ?? 15);
        $min = (int) ($p['min_attempts'] ?? 50);

        return $this->trunkStats()->filter(fn ($r) => $r->attempts >= $min && $r->answered / $r->attempts * 100 < $asr)
            ->map(fn ($r) => ['key' => "vendor_asr_low:{$r->trunk_id}", 'account_id' => $r->account_id, 'trunk_id' => $r->trunk_id,
                'title' => sprintf('%s / %s: ASR %.1f%% over the last hour', $this->code($r->account_id), $r->name, $r->answered / $r->attempts * 100),
                'details' => ['attempts' => (int) $r->attempts, 'answered' => (int) $r->answered]])->values()->all();
    }

    private function checkVendorPddHigh(array $p): array
    {
        $limit = (int) ($p['pdd_ms'] ?? 8000);
        $min = (int) ($p['min_attempts'] ?? 30);

        return $this->trunkStats()->filter(fn ($r) => $r->pdd_n >= $min && $r->pdd > $limit)
            ->map(fn ($r) => ['key' => "vendor_pdd_high:{$r->trunk_id}", 'account_id' => $r->account_id, 'trunk_id' => $r->trunk_id,
                'title' => sprintf('%s / %s: average PDD %.1fs over the last hour', $this->code($r->account_id), $r->name, $r->pdd / 1000),
                'details' => ['pdd_ms' => (int) round($r->pdd), 'measured' => (int) $r->pdd_n]])->values()->all();
    }

    /**
     * Carriers whose calls out are being diverted (their bi-directional lines
     * reached the divert point, until they're back under the resume point),
     * or whose calls in were refused lately (all lines in use).
     */
    private function checkCarrierLinesFull(array $p): array
    {
        $minutes = max(1, (int) ($p['minutes'] ?? 10));
        $rows = DB::table('carrier_overflows as o')->join('accounts as a', 'a.id', '=', 'o.account_id')
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('o.direction', 'out')->where('o.active', true))
                ->orWhere(fn ($q) => $q->where('o.direction', 'in')->where('o.last_at', '>=', now()->subMinutes($minutes))))
            ->whereNotIn('o.account_id', $this->excluded())
            ->orderBy('o.account_id')->get(['o.*', 'a.code', 'a.name']);

        return $rows->groupBy('account_id')->map(function (Collection $events, int|string $id) {
            $out = $events->firstWhere('direction', 'out');
            $in = $events->firstWhere('direction', 'in');
            $trunk = DB::table('trunks')->where('account_id', $id)->orderBy('id')->first(['id', 'max_total', 'divert_at_pct', 'resume_below_pct']);
            $total = (int) ($trunk->max_total ?? $events->first()->max_total);
            $divert = (int) ($trunk->divert_at_pct ?? 85);
            $resume = (int) ($trunk->resume_below_pct ?? 50);
            $code = $events->first()->code;
            $title = $out
                ? sprintf('%s at %d%% of its %d bi-directional lines: new calls out go to other carriers, even at a loss, until under %d%%', $code, $divert, $total, $resume)
                : sprintf('%s: all %d bi-directional lines in use, calls in refused', $code, $total);
            if ($out && $in) {
                $title .= '; calls in refused too';
            }

            return ['key' => "carrier_lines_full:{$id}", 'account_id' => (int) $id, 'trunk_id' => $trunk?->id,
                'title' => $title,
                'details' => array_filter([
                    'carrier' => $events->first()->name,
                    'bi_directional_lines' => $total,
                    'divert_at_percent' => $divert,
                    'back_to_normal_under_percent' => $resume,
                    'calls_up_when_diverting_started' => $out ? (int) $out->calls : null,
                    'diverting_since' => $out ? (string) $out->started_at : null,
                    'calls_in_refused_last_at' => $in ? (string) $in->last_at : null,
                ], fn ($v) => $v !== null)];
        })->values()->all();
    }

    private function checkGatewayFailing(array $p): array
    {
        $n = (int) ($p['attempts'] ?? 20);
        $rows = DB::select(<<<'SQL'
            SELECT x.gateway_id, g.name, g.trunk_id, t.account_id, count(*) AS n
            FROM (
                SELECT gateway_id, answered_at,
                       row_number() OVER (PARTITION BY gateway_id ORDER BY started_at DESC) AS rn
                FROM cdr_attempts
                WHERE started_at >= now() - interval '1 hour' AND gateway_id IS NOT NULL
            ) x
            JOIN gateways g ON g.id = x.gateway_id
            JOIN trunks t ON t.id = g.trunk_id
            WHERE x.rn <= ? AND t.account_id <> ALL (?::bigint[])
            GROUP BY x.gateway_id, g.name, g.trunk_id, t.account_id
            HAVING count(*) >= ? AND count(x.answered_at) = 0
        SQL, [$n, '{'.implode(',', $this->excluded()).'}', $n]);

        return array_map(fn ($r) => ['key' => "gateway_failing:{$r->gateway_id}", 'account_id' => $r->account_id, 'trunk_id' => $r->trunk_id,
            'gateway_id' => $r->gateway_id, 'title' => "Gateway {$r->name}: last {$r->n} attempts all failed",
            'details' => ['attempts' => (int) $r->n]], $rows);
    }

    // --- server health ---

    /** @return list<array<string, mixed>>|null null when the rule's checks have no reading yet */
    private function healthFindings(string $type): ?array
    {
        $checks = array_values(array_filter($this->health ??= SystemHealth::checks(), fn ($c) => $c['rule'] === $type));
        if ($checks === [] || collect($checks)->contains(fn ($c) => $c['state'] === 'unknown' && ! $c['alert'])) {
            return $checks === [] ? [] : null;
        }

        return array_values(array_map(fn ($c) => ['key' => "{$type}:{$c['key']}", 'title' => "{$c['label']}: {$c['summary']}",
            'details' => array_filter($c['details'], fn ($v) => is_scalar($v))], array_filter($checks, fn ($c) => $c['alert'])));
    }

    // --- high availability ---

    private function checkHaBackup(array $p): array
    {
        if (HighAvailability::role() !== 'primary') {
            return [];
        }
        $backup = HighAvailability::backup();
        $peer = config('softswitch.ha.peer');
        $maxLag = (int) ($p['max_lag_minutes'] ?? 5) * 60;
        if (! $backup['connected']) {
            return [['key' => 'ha_backup', 'title' => "The backup server ({$peer}) is not connected",
                'details' => ['backup' => $peer, 'state' => $backup['state'] ?? 'disconnected']]];
        }
        if ($backup['lag'] > $maxLag) {
            return [['key' => 'ha_backup', 'title' => 'The backup server is '.intdiv($backup['lag'], 60).' minutes behind',
                'details' => ['backup' => $peer, 'lag_seconds' => $backup['lag']]]];
        }

        return [];
    }
}
