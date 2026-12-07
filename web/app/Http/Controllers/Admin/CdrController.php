<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Cdr;
use App\Services\CdrCsv;
use App\Models\Trunk;
use App\Services\Router;
use App\Support\AiSettings;
use App\Support\CdrFilters;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Call records: list with filters and a summary, per-call detail with every
 * vendor attempt, and CSV export.
 */
class CdrController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = CdrFilters::fromRequest($request);

        $cdrs = $filters->apply(Cdr::query())
            ->with(['customer:id,code', 'vendor:id,code', 'trunk:id,name'])
            ->orderByDesc('started_at')->orderByDesc('id')
            ->simplePaginate(50)
            ->withQueryString()
            ->through(fn (Cdr $c) => [
                ...$c->only(['id', 'started_at', 'caller', 'callee', 'destination', 'billsec', 'sip_code', 'hangup_cause',
                    'attempts', 'sell_cost', 'buy_cost']),
                'answered' => $c->answered_at !== null,
                'flow' => $c->flow(),
                'did' => $c->did,
                'customer' => $c->customer?->code,
                'vendor' => $c->vendor?->code,
                'trunk' => $c->trunk?->name,
                'margin' => $c->margin(),
                'has_pcap' => $c->pcap_path !== null,
                // Made about a minute after the call ends (Settings → Call captures).
                'pcap_pending' => $c->pcap_path === null && $c->sip_call_id !== null && ($c->ended_at ?? $c->started_at)?->gt(now()->subMinutes(3)),
            ]);

        return Inertia::render('cdrs/Index', [
            'cdrs' => $cdrs,
            'summary' => self::summary($filters),
            'filters' => $filters->query(),
            // Totals assume one billing currency: show the one most accounts use.
            'currency' => Account::query()->groupBy('currency')->orderByRaw('count(*) desc')->value('currency') ?? 'USD',
            'options' => [
                'customers' => Account::query()->customers()->orderBy('code')->get(['id', 'code', 'name']),
                'vendors' => Account::query()->vendors()->orderBy('code')->get(['id', 'code', 'name']),
                'trunks' => Trunk::query()->with('account:id,code')->orderBy('name')->get(['id', 'name', 'account_id'])
                    ->map(fn (Trunk $t) => ['id' => $t->id, 'label' => "{$t->account->code} / {$t->name}"]),
            ],
        ]);
    }

    public function show(Cdr $cdr): Response
    {
        $cdr->load(['customer:id,code,name,currency', 'vendor:id,code,name', 'trunk:id,name', 'gateway:id,name',
            'attemptLog' => fn ($q) => $q->orderBy('attempt'), 'attemptLog.trunk:id,name,account_id', 'attemptLog.trunk.account:id,code',
            'attemptLog.gateway:id,name']);

        return Inertia::render('cdrs/Show', [
            'cdr' => [
                ...$cdr->only(['id', 'uuid', 'direction', 'caller', 'callee', 'destination', 'started_at', 'answered_at', 'ended_at', 'billsec',
                    'sip_code', 'hangup_cause', 'attempts', 'sell_prefix', 'sell_rate', 'sell_cost', 'buy_prefix', 'buy_rate', 'buy_cost',
                    'rated_at', 'posted_at', 'stir_attest', 'stir_verstat']),
                'source_ip' => $cdr->source_ip,
                'margin' => $cdr->margin(),
                'currency' => $cdr->customer?->currency ?? 'USD',
                'customer' => $cdr->customer?->only(['id', 'code', 'name']),
                'vendor' => $cdr->vendor?->only(['id', 'code', 'name']),
                'flow' => $cdr->flow(),
                'did' => $cdr->did,
                'trunk' => $cdr->trunk?->only(['id', 'name']),
                'gateway' => $cdr->gateway?->name,
                'reason' => Router::REASONS[$cdr->hangup_cause] ?? null,
                'has_pcap' => $cdr->pcap_path !== null,
                'pcap_pending' => $cdr->pcap_path === null && $cdr->sip_call_id !== null && ($cdr->ended_at ?? $cdr->started_at)?->gt(now()->subMinutes(3)),
                'media' => self::mediaSummary($cdr->media),
            ],
            // Diagnose with AI: which AIs have a key (none: the button points to Settings → API Keys).
            'aiProviders' => collect(AiSettings::forPage())->where('configured', true)->pluck('label')->values(),
            'attempts' => $cdr->attemptLog->map(fn ($a) => [
                ...$a->only(['attempt', 'buy_prefix', 'buy_rate', 'started_at', 'ended_at', 'sip_code', 'hangup_cause']),
                'answered' => $a->answered_at !== null,
                'trunk' => $a->trunk ? "{$a->trunk->account->code} / {$a->trunk->name}" : null,
                'trunk_id' => $a->trunk_id,
                'gateway' => $a->gateway?->name,
                'media' => self::mediaSummary($a->media),
            ]),
        ]);
    }

    /** The few media figures worth showing on the page (packets each way, codec, MOS). */
    private static function mediaSummary(?array $m): ?array
    {
        if (! $m) {
            return null;
        }
        $int = fn (string $k) => isset($m[$k]) && is_numeric($m[$k]) ? (int) $m[$k] : null;

        return [
            'codec' => $m['rtp_use_codec_name'] ?? $m['read_codec'] ?? null,
            'packets_in' => $int('rtp_audio_in_media_packet_count') ?? $int('rtp_audio_in_packet_count'),
            'packets_out' => $int('rtp_audio_out_media_packet_count') ?? $int('rtp_audio_out_packet_count'),
            'mos' => isset($m['rtp_audio_in_mos']) && is_numeric($m['rtp_audio_in_mos']) ? round((float) $m['rtp_audio_in_mos'], 2) : null,
            'remote' => isset($m['remote_media_ip']) ? $m['remote_media_ip'].(isset($m['remote_media_port']) ? ':'.$m['remote_media_port'] : '') : null,
        ];
    }

    public function export(Request $request): StreamedResponse
    {
        $filters = CdrFilters::fromRequest($request);
        $name = sprintf('cdrs-%s-to-%s.csv', $filters->from->format('Ymd-Hi'), $filters->to->format('Ymd-Hi'));

        return response()->streamDownload(function () use ($filters) {
            $out = fopen('php://output', 'w');
            CdrCsv::write($out, $filters, fn () => flush());
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** The call's SIP capture (Settings → Call captures), for Wireshark. */
    public function pcap(Cdr $cdr): StreamedResponse
    {
        abort_unless($cdr->pcap_path && Storage::disk('local')->exists($cdr->pcap_path), 404, 'There is no capture for this call.');
        $name = sprintf('call-%s-%s.pcap', $cdr->started_at->utc()->format('Ymd-His'), preg_replace('/[^0-9A-Za-z]/', '', (string) ($cdr->destination ?? $cdr->callee)));

        return Storage::disk('local')->download($cdr->pcap_path, $name, ['Content-Type' => 'application/vnd.tcpdump.pcap']);
    }

    /**
     * Neutralise spreadsheet formulas in exported text (caller IDs and numbers
     * come from the network). Plain signed numbers like +15145550100 are kept.
     */
    public static function cell(mixed $value): mixed
    {
        if (! is_string($value) || $value === '' || preg_match('/^[+-]?\d+(\.\d+)?$/', $value)) {
            return $value;
        }

        return in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }

    public static function summary(CdrFilters $filters): array
    {
        $row = $filters->apply(Cdr::query())->toBase()->selectRaw(
            'count(*) AS calls,
             count(answered_at) AS answered,
             count(*) FILTER (WHERE attempts > 0) AS routed,
             count(*) FILTER (WHERE '.Cdr::BUSY_SQL.') AS busy,
             count(*) FILTER (WHERE '.Cdr::MISSED_SQL.') AS missed,
             count(*) FILTER (WHERE answered_at IS NULL AND attempts = 0 AND '.Cdr::NOT_BUSY_OR_MISSED_SQL.') AS rejected,
             coalesce(sum(billsec), 0) AS billsec,
             coalesce(sum(sell_cost), 0) AS sell,
             coalesce(sum(buy_cost), 0) AS buy'
        )->first();

        $answered = (int) $row->answered;

        return [
            'calls' => (int) $row->calls,
            'answered' => $answered,
            // Refused before any carrier was tried (answered PBX calls need no carrier, so they aren't counted).
            'rejected' => (int) $row->rejected,
            // The called party was busy: an outcome, not a failure.
            'busy' => (int) $row->busy,
            // The caller hung up before it was answered: an outcome, not a failure.
            'missed' => (int) $row->missed,
            'failed' => (int) $row->calls - $answered - (int) $row->busy - (int) $row->missed,
            // ASR over calls that reached a carrier; refusals before routing don't count against carriers.
            'asr' => (int) $row->routed > 0 ? round($answered / (int) $row->routed * 100, 1) : null,
            'acd' => $answered > 0 ? (int) round((int) $row->billsec / $answered) : null,
            'minutes' => round((int) $row->billsec / 60, 1),
            // Exact decimals from PostgreSQL (never floats for money).
            'sell' => bcadd((string) $row->sell, '0', 6),
            'buy' => bcadd((string) $row->buy, '0', 6),
            'margin' => bcsub((string) $row->sell, (string) $row->buy, 6),
        ];
    }
}
