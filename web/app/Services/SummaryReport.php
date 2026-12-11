<?php

namespace App\Services;

use App\Models\Alert;
use App\Models\Cdr;
use App\Support\Billing;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Settings → Reports → a summary report: the figures for one period, by
 * section, from the call records (cdrs is partitioned by month, so every
 * query is bounded by started_at). The same figures go to the AI for its
 * analysis, and into the HTML report and email.
 */
final class SummaryReport
{
    public const SECTIONS = [
        'traffic' => 'Traffic overview',
        'top_customers' => 'Top 5 customers',
        'top_carriers' => 'Top 5 carriers',
        'top_destinations' => 'Top 5 destinations',
        'busiest_hours' => 'Calls by hour',
        'carrier_peaks' => 'Carrier peak concurrent calls',
        'failures' => 'Errors and failed calls',
        'abuse' => 'Possible abuse and fraud',
        'quality' => 'Carrier quality',
        'billing' => 'Revenue and margin',
        'alerts' => 'Alerts raised',
    ];

    /** Calls answered for less than this many seconds count as "short" (robocalls, wangiri, bad audio). */
    public const SHORT_CALL_SECONDS = 6;

    /** @return array<string, mixed> the figures, by section (only those asked for) */
    public function build(CarbonImmutable $from, CarbonImmutable $to, string $timezone, array $sections): array
    {
        $data = ['period' => ['from' => $from->toIso8601String(), 'to' => $to->toIso8601String(), 'timezone' => $timezone]];
        foreach (array_keys(self::SECTIONS) as $section) {
            if (! in_array($section, $sections, true) || ($section === 'billing' && ! Billing::enabled())) {
                continue;
            }
            $data[$section] = match ($section) {
                'traffic' => $this->traffic($from, $to),
                'top_customers' => $this->topCustomers($from, $to),
                'top_carriers' => $this->topCarriers($from, $to),
                'top_destinations' => $this->topDestinations($from, $to),
                'busiest_hours' => $this->hours($from, $to, $timezone),
                'carrier_peaks' => $this->carrierPeaks($from, $to, $timezone),
                'failures' => $this->failures($from, $to),
                'abuse' => $this->abuse($from, $to),
                'quality' => $this->quality($from, $to),
                'billing' => $this->billing($from, $to),
                'alerts' => $this->alerts($from, $to),
            };
        }

        return $data;
    }

    private function totals(CarbonImmutable $from, CarbonImmutable $to): array
    {
        [$busy, $missed] = [Cdr::BUSY_SQL, Cdr::MISSED_SQL];
        $r = DB::selectOne(<<<SQL
            SELECT count(*) AS calls,
                   count(*) FILTER (WHERE direction = 'pbx_in') AS received,
                   count(*) FILTER (WHERE direction IN ('carrier', 'pbx_out')) AS made,
                   count(*) FILTER (WHERE direction = 'pbx_local') AS internal,
                   count(*) FILTER (WHERE answered_at IS NOT NULL) AS answered,
                   count(*) FILTER (WHERE {$busy}) AS busy,
                   count(*) FILTER (WHERE {$missed}) AS missed,
                   coalesce(sum(billsec), 0) AS seconds,
                   coalesce(sum(billsec) FILTER (WHERE direction = 'pbx_in'), 0) AS received_seconds,
                   coalesce(sum(billsec) FILTER (WHERE direction IN ('carrier', 'pbx_out')), 0) AS made_seconds,
                   count(DISTINCT customer_account_id) AS customers
            FROM cdrs WHERE started_at >= ? AND started_at < ?
            SQL, [$from, $to]);

        return [
            'calls' => (int) $r->calls, 'received' => (int) $r->received, 'made' => (int) $r->made, 'internal' => (int) $r->internal,
            'answered' => (int) $r->answered, 'busy' => (int) $r->busy, 'missed' => (int) $r->missed, 'asr' => $r->calls > 0 ? round($r->answered * 100 / $r->calls, 1) : null,
            'minutes' => round($r->seconds / 60, 1), 'received_minutes' => round($r->received_seconds / 60, 1), 'made_minutes' => round($r->made_seconds / 60, 1),
            'acd_seconds' => $r->answered > 0 ? (int) round($r->seconds / $r->answered) : null, 'active_customers' => (int) $r->customers,
        ];
    }

    private function traffic(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $now = $this->totals($from, $to);
        $before = $this->totals($from->sub($from->diff($to)), $from);
        $change = fn ($a, $b) => $b > 0 ? round(($a - $b) * 100 / $b, 1) : null;

        return [...$now, 'previous_period' => ['calls' => $before['calls'], 'minutes' => $before['minutes'], 'asr' => $before['asr']],
            'change_percent' => ['calls' => $change($now['calls'], $before['calls']), 'minutes' => $change($now['minutes'], $before['minutes'])]];
    }

    private function topCustomers(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return array_map(fn ($r) => [
            'customer' => "{$r->name} ({$r->code})", 'calls' => (int) $r->calls, 'answered' => (int) $r->answered,
            'minutes' => round($r->seconds / 60, 1), 'asr' => round($r->answered * 100 / max(1, $r->calls), 1),
        ], DB::select(<<<'SQL'
            SELECT a.name, a.code, count(*) AS calls, count(*) FILTER (WHERE c.answered_at IS NOT NULL) AS answered, coalesce(sum(c.billsec), 0) AS seconds
            FROM cdrs c JOIN accounts a ON a.id = c.customer_account_id
            WHERE c.started_at >= ? AND c.started_at < ?
            GROUP BY a.id, a.name, a.code ORDER BY seconds DESC, calls DESC LIMIT 5
            SQL, [$from, $to]));
    }

    private function topCarriers(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return array_map(fn ($r) => ['carrier' => "{$r->name} ({$r->code})", 'calls' => (int) $r->calls, 'minutes' => round($r->seconds / 60, 1)],
            DB::select(<<<'SQL'
                SELECT a.name, a.code, count(*) AS calls, coalesce(sum(c.billsec), 0) AS seconds
                FROM cdrs c JOIN accounts a ON a.id = c.vendor_account_id
                WHERE c.started_at >= ? AND c.started_at < ? AND c.answered_at IS NOT NULL
                GROUP BY a.id, a.name, a.code ORDER BY seconds DESC LIMIT 5
                SQL, [$from, $to]));
    }

    private function topDestinations(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return array_map(fn ($r) => ['destination' => $r->destination, 'calls' => (int) $r->calls, 'answered' => (int) $r->answered,
            'minutes' => round($r->seconds / 60, 1)], DB::select(<<<'SQL'
                SELECT coalesce(sell_destination, 'Prefix ' || sell_prefix, 'Unrated') AS destination, count(*) AS calls,
                       count(*) FILTER (WHERE answered_at IS NOT NULL) AS answered, coalesce(sum(billsec), 0) AS seconds
                FROM cdrs WHERE started_at >= ? AND started_at < ? AND direction IN ('carrier', 'pbx_out')
                GROUP BY 1 ORDER BY seconds DESC, calls DESC LIMIT 5
                SQL, [$from, $to]));
    }

    private function hours(CarbonImmutable $from, CarbonImmutable $to, string $timezone): array
    {
        $rows = DB::select(<<<'SQL'
            SELECT extract(hour FROM started_at AT TIME ZONE ?)::int AS hour, count(*) AS calls, coalesce(sum(billsec), 0) AS seconds
            FROM cdrs WHERE started_at >= ? AND started_at < ? GROUP BY 1 ORDER BY 1
            SQL, [$timezone, $from, $to]);
        $byHour = array_fill(0, 24, ['calls' => 0, 'minutes' => 0.0]);
        foreach ($rows as $r) {
            $byHour[$r->hour] = ['calls' => (int) $r->calls, 'minutes' => round($r->seconds / 60, 1)];
        }
        $peak = array_keys($byHour, max($byHour))[0] ?? 0;

        return ['by_hour' => $byHour, 'busiest_hour' => sprintf('%02d:00-%02d:00', $peak, ($peak + 1) % 24), 'busiest_hour_calls' => $byHour[$peak]['calls']];
    }

    /**
     * The most calls each carrier had up at once, per hour of the period (in
     * the report's time zone): calls out (each attempt on its trunks, from the
     * INVITE to the end, ringing included: it holds a channel) and calls in
     * (to our DIDs it provides), together and apart. A sweep over the calls'
     * starts and ends; each hour also starts with the calls already up.
     *
     * @return list<array<string, mixed>> carriers by peak, busiest first
     */
    private function carrierPeaks(CarbonImmutable $from, CarbonImmutable $to, string $timezone): array
    {
        // Calls up when the period starts began before it (calls last at most a few hours).
        $since = $from->subDay();
        $rows = DB::select(<<<'SQL'
            WITH legs AS (
                SELECT t.account_id AS carrier, 'out' AS dir, x.started_at AS s, greatest(coalesce(x.ended_at, x.started_at), x.started_at) AS e
                FROM cdr_attempts x JOIN trunks t ON t.id = x.trunk_id
                WHERE x.cdr_started_at >= :since AND x.cdr_started_at < :to
                UNION ALL
                SELECT c.vendor_account_id, 'in', c.started_at, greatest(coalesce(c.ended_at, c.started_at), c.started_at)
                FROM cdrs c
                WHERE c.direction = 'pbx_in' AND c.vendor_account_id IS NOT NULL AND c.started_at >= :since2 AND c.started_at < :to2
            ),
            inside AS (SELECT * FROM legs WHERE s < :to3 AND e > :from),
            hours AS (
                SELECT h AT TIME ZONE :tz AS h
                FROM generate_series(:from2::timestamptz AT TIME ZONE :tz2, (:to4::timestamptz AT TIME ZONE :tz3) - interval '1 hour', interval '1 hour') h
            ),
            -- +1 at a start, -1 at an end, 0 at each hour's start; ends sort before starts at the same moment.
            events AS (
                SELECT carrier, dir, greatest(s, :from3::timestamptz) AS t, 1 AS d FROM inside
                UNION ALL SELECT carrier, dir, e, -1 FROM inside WHERE e < :to5
                UNION ALL SELECT c.carrier, x.dir, h.h, 0
                    FROM (SELECT DISTINCT carrier FROM inside) c CROSS JOIN (VALUES ('in'), ('out')) x(dir) CROSS JOIN hours h
            ),
            running AS (
                SELECT carrier, dir, t,
                       sum(d) OVER (PARTITION BY carrier ORDER BY t, d) AS total,
                       sum(d) OVER (PARTITION BY carrier, dir ORDER BY t, d) AS one
                FROM events
            )
            SELECT carrier, date_trunc('hour', t AT TIME ZONE :tz4) AS hour, max(total) AS peak,
                   coalesce(max(one) FILTER (WHERE dir = 'out'), 0) AS peak_out, coalesce(max(one) FILTER (WHERE dir = 'in'), 0) AS peak_in
            FROM running GROUP BY 1, 2 ORDER BY 1, 2
            SQL, ['since' => $since, 'to' => $to, 'since2' => $since, 'to2' => $to, 'to3' => $to, 'from' => $from,
            'from2' => $from, 'tz' => $timezone, 'tz2' => $timezone, 'to4' => $to, 'tz3' => $timezone,
            'from3' => $from, 'to5' => $to, 'tz4' => $timezone]);
        if (! $rows) {
            return [];
        }

        $carriers = DB::table('accounts')->whereIn('id', array_unique(array_column($rows, 'carrier')))->get(['id', 'name', 'code'])->keyBy('id');
        // Their limits: calls out over all their trunks (none if a trunk has none), calls in on the trunk their DIDs count against.
        $limits = collect(DB::select(<<<'SQL'
            SELECT account_id, CASE WHEN count(*) = count(max_channels) THEN sum(max_channels) END AS out,
                   (array_agg(max_inbound ORDER BY id))[1] AS in
            FROM trunks GROUP BY account_id
            SQL))->keyBy('account_id');
        $oneDay = $from->diffInHours($to) <= 25;
        $span = fn (string $hour) => CarbonImmutable::parse($hour)->format('H:00').'-'.CarbonImmutable::parse($hour)->addHour()->format('H:00');

        $out = [];
        foreach (collect($rows)->groupBy('carrier') as $id => $hours) {
            $hours = $hours->map(fn ($r) => ['hour' => $r->hour, 'peak' => (int) $r->peak, 'out' => (int) $r->peak_out, 'in' => (int) $r->peak_in]);
            $top = $hours->sortByDesc('peak')->first(); // the earliest hour of the highest peak
            $a = $carriers[$id] ?? null;
            $out[] = [
                'carrier' => $a ? "{$a->name} ({$a->code})" : "Carrier #{$id}",
                'peak' => $top['peak'],
                'peak_at' => ($oneDay ? '' : CarbonImmutable::parse($top['hour'])->format('Y-m-d').' ').$span($top['hour']),
                'peak_out' => $hours->max('out'),
                'peak_in' => $hours->max('in'),
                'limit_out' => isset($limits[$id]->out) ? (int) $limits[$id]->out : null,
                'limit_in' => isset($limits[$id]->in) ? (int) $limits[$id]->in : null,
                // A day: every hour. Longer: each day's peak and when it was.
                ...$oneDay
                    ? ['by_hour' => $hours->map(fn ($h) => ['hour' => $span($h['hour']), 'peak' => $h['peak'], 'out' => $h['out'], 'in' => $h['in']])->values()->all()]
                    : ['by_day' => $hours->groupBy(fn ($h) => substr($h['hour'], 0, 10))->map(function ($day, $date) use ($span) {
                        $top = $day->sortByDesc('peak')->first();

                        return ['day' => $date, 'peak' => $top['peak'], 'hour' => $span($top['hour']), 'out' => $day->max('out'), 'in' => $day->max('in')];
                    })->values()->all()],
            ];
        }
        usort($out, fn ($a, $b) => $b['peak'] <=> $a['peak'] ?: strcmp($a['carrier'], $b['carrier']));

        return $out;
    }

    private function failures(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $notBusyOrMissed = Cdr::NOT_BUSY_OR_MISSED_SQL; // busy and missed aren't failures
        $causes = DB::select(<<<SQL
            SELECT coalesce(hangup_cause, 'unknown') AS cause, sip_code, count(*) AS calls
            FROM cdrs WHERE started_at >= ? AND started_at < ? AND answered_at IS NULL
              AND {$notBusyOrMissed}
            GROUP BY 1, 2 ORDER BY calls DESC LIMIT 8
            SQL, [$from, $to]);
        $carriers = DB::select(<<<'SQL'
            SELECT a.name, t.name AS trunk, x.sip_code, count(*) AS attempts
            FROM cdr_attempts x JOIN trunks t ON t.id = x.trunk_id JOIN accounts a ON a.id = t.account_id
            WHERE x.cdr_started_at >= ? AND x.cdr_started_at < ? AND x.answered_at IS NULL AND x.sip_code >= 500
            GROUP BY 1, 2, 3 ORDER BY attempts DESC LIMIT 5
            SQL, [$from, $to]);

        return [
            'not_answered' => array_map(fn ($r) => ['cause' => $r->cause, 'sip_code' => $r->sip_code, 'calls' => (int) $r->calls,
                'meaning' => Router::REASONS[$r->cause] ?? null], $causes),
            'carrier_errors_5xx' => array_map(fn ($r) => ['carrier' => "{$r->name} / {$r->trunk}", 'sip_code' => (int) $r->sip_code, 'attempts' => (int) $r->attempts], $carriers),
        ];
    }

    private function abuse(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $unknown = DB::select(<<<'SQL'
            SELECT host(source_ip) AS ip, count(*) AS attempts, count(DISTINCT callee) AS numbers
            FROM cdrs WHERE started_at >= ? AND started_at < ? AND hangup_cause = 'unknown_customer' AND source_ip IS NOT NULL
            GROUP BY 1 ORDER BY attempts DESC LIMIT 5
            SQL, [$from, $to]);
        $refused = DB::select(<<<'SQL'
            SELECT coalesce(a.name || ' (' || a.code || ')', 'Unknown') AS customer, c.hangup_cause AS reason, count(*) AS calls
            FROM cdrs c LEFT JOIN accounts a ON a.id = c.customer_account_id
            WHERE c.started_at >= ? AND c.started_at < ?
              AND c.hangup_cause IN ('blocked_destination', 'blocked_number', 'destination_not_allowed', 'insufficient_funds', 'channel_limit', 'account_inactive', 'intl_call_cap', 'intl_spend_cap')
            GROUP BY 1, 2 ORDER BY calls DESC LIMIT 8
            SQL, [$from, $to]);
        $short = DB::select(<<<'SQL'
            SELECT a.name || ' (' || a.code || ')' AS customer, count(*) AS answered,
                   count(*) FILTER (WHERE c.billsec < ?) AS short, count(DISTINCT c.destination) AS numbers
            FROM cdrs c JOIN accounts a ON a.id = c.customer_account_id
            WHERE c.started_at >= ? AND c.started_at < ? AND c.answered_at IS NOT NULL
            GROUP BY a.id, a.name, a.code HAVING count(*) >= 50 AND count(*) FILTER (WHERE c.billsec < ?) * 100 / count(*) >= 40
            ORDER BY short DESC LIMIT 5
            SQL, [self::SHORT_CALL_SECONDS, $from, $to, self::SHORT_CALL_SECONDS]);
        // A customer suddenly sending far more calls than in the period before (hacked PBX, toll fraud).
        $length = $from->diff($to);
        $spikes = DB::select(<<<'SQL'
            SELECT a.name || ' (' || a.code || ')' AS customer,
                   count(*) FILTER (WHERE c.started_at >= ?) AS now, count(*) FILTER (WHERE c.started_at < ?) AS before
            FROM cdrs c JOIN accounts a ON a.id = c.customer_account_id
            WHERE c.started_at >= ? AND c.started_at < ?
            GROUP BY a.id, a.name, a.code
            HAVING count(*) FILTER (WHERE c.started_at >= ?) >= 100
               AND count(*) FILTER (WHERE c.started_at >= ?) > 3 * greatest(count(*) FILTER (WHERE c.started_at < ?), 1)
            ORDER BY now DESC LIMIT 5
            SQL, [$from, $from, $from->sub($length), $to, $from, $from, $from]);

        return [
            'unknown_sources' => array_map(fn ($r) => ['ip' => $r->ip, 'attempts' => (int) $r->attempts, 'numbers_tried' => (int) $r->numbers], $unknown),
            'unknown_attempts_total' => (int) DB::scalar("SELECT count(*) FROM cdrs WHERE started_at >= ? AND started_at < ? AND hangup_cause = 'unknown_customer'", [$from, $to]),
            'refused_by_customer' => array_map(fn ($r) => ['customer' => $r->customer, 'reason' => $r->reason, 'calls' => (int) $r->calls,
                'meaning' => Router::REASONS[$r->reason] ?? null], $refused),
            'mostly_short_calls' => array_map(fn ($r) => ['customer' => $r->customer, 'answered' => (int) $r->answered, 'short' => (int) $r->short,
                'short_percent' => round($r->short * 100 / max(1, $r->answered), 1), 'distinct_numbers' => (int) $r->numbers], $short),
            'traffic_spikes' => array_map(fn ($r) => ['customer' => $r->customer, 'calls' => (int) $r->now, 'previous_period' => (int) $r->before], $spikes),
        ];
    }

    private function quality(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return array_map(fn ($r) => ['carrier' => "{$r->name} / {$r->trunk}", 'attempts' => (int) $r->attempts,
            'asr' => round($r->answered * 100 / max(1, $r->attempts), 1), 'avg_pdd_ms' => $r->pdd !== null ? (int) $r->pdd : null],
            DB::select(<<<'SQL'
                SELECT a.name, t.name AS trunk, count(*) AS attempts, count(*) FILTER (WHERE x.answered_at IS NOT NULL) AS answered, avg(x.pdd_ms) AS pdd
                FROM cdr_attempts x JOIN trunks t ON t.id = x.trunk_id JOIN accounts a ON a.id = t.account_id
                WHERE x.cdr_started_at >= ? AND x.cdr_started_at < ?
                GROUP BY a.id, a.name, t.id, t.name HAVING count(*) >= 20
                ORDER BY count(*) FILTER (WHERE x.answered_at IS NOT NULL)::numeric / count(*) LIMIT 5
                SQL, [$from, $to]));
    }

    private function billing(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return array_map(fn ($r) => ['currency' => $r->currency, 'revenue' => round((float) $r->sell, 2), 'cost' => round((float) $r->buy, 2),
            'margin' => round((float) $r->sell - (float) $r->buy, 2), 'unrated_answered_calls' => (int) $r->unrated],
            DB::select(<<<'SQL'
                SELECT coalesce(a.currency, 'USD') AS currency, coalesce(sum(c.sell_cost), 0) AS sell, coalesce(sum(c.buy_cost), 0) AS buy,
                       count(*) FILTER (WHERE c.answered_at IS NOT NULL AND c.sell_cost IS NULL AND c.direction <> 'pbx_local') AS unrated
                FROM cdrs c LEFT JOIN accounts a ON a.id = c.customer_account_id
                WHERE c.started_at >= ? AND c.started_at < ?
                GROUP BY 1 ORDER BY sell DESC
                SQL, [$from, $to]));
    }

    private function alerts(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return Alert::query()->where('opened_at', '>=', $from)->where('opened_at', '<', $to)->orderByDesc('opened_at')->limit(10)
            ->get(['type', 'severity', 'status', 'title', 'action_taken', 'opened_at'])
            ->map(fn (Alert $a) => [...$a->only(['type', 'severity', 'status', 'title', 'action_taken']), 'opened_at' => $a->opened_at->toIso8601String()])
            ->all();
    }
}
