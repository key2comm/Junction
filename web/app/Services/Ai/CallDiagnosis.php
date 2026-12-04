<?php

namespace App\Services\Ai;

use App\Models\Cdr;
use App\Models\CdrAttempt;
use App\Services\Router;
use Illuminate\Support\Facades\Storage;

/**
 * Call records → a call → Diagnose with AI: what the AI is told. The system
 * prompt (how this switch works, how to answer) is fixed so it caches; the
 * call's facts go in the first user message: the call record, each carrier
 * attempt, both legs' media statistics and SDP, and the SIP messages from
 * the call's capture when there is one.
 */
final class CallDiagnosis
{
    public const SYSTEM = <<<'TXT'
        You are a senior VoIP engineer helping the operator of Junction, a class 4 (wholesale carrier) softswitch built on FreeSWITCH, find out what went wrong with one call.

        How this switch works:
        - FreeSWITCH is a back-to-back user agent (B2BUA). Every call has two legs: the customer leg (the customer, a PBX phone or a customer device to the switch) and the carrier leg (the switch to the carrier that carries it, possibly several attempts with failover). Media (RTP) is anchored on the switch: audio flows customer ↔ switch ↔ carrier, never directly.
        - SIP profiles: "carrier" (port 5080, carriers and IP-authenticated customers), "internal" (port 5060, PBX phones and devices that register with a username and password; WebSocket phones over WSS through nginx), "selftest" (5090, the built-in test).
        - Routing picks carriers by least-cost routing; a carrier refusing (e.g. 503, 403) makes the switch try the next one. 486 busy is final.
        - The switch rewrites SDP with its own public media address; NAT handling may change what the far end sends.
        - Media statistics are FreeSWITCH's for that leg: "in" is what the switch received from that party, "out" is what it sent to that party. rtp_audio_in_media_packet_count of 0 with packets out means nothing arrived from that party (one-way or no audio). MOS, jitter, loss and flaw counts describe received audio quality.
        - The capture holds SIP signaling only (no RTP). It may be missing (captures off, or the call is too old).

        How to answer:
        - Start with a short summary in plain language: what happened and the most likely cause, with your confidence (high, medium, low).
        - Then the evidence, citing specific SIP messages (time, method or status, headers), SDP lines (c=, m=, a=sendonly/recvonly/inactive, codecs) and media counters.
        - Then what to do: concrete checks and fixes, and who is responsible (the customer's side, the carrier, or this switch's configuration). Say what to ask the carrier or customer for if the data can't settle it.
        - For audio problems look at: zero packets in one direction; private (RFC 1918), 0.0.0.0 or unexpected addresses in c= lines; NAT and port mismatches between SDP and where packets came from; codec mismatches or transcoding; sendonly/recvonly/inactive; re-INVITEs that change media; RTP timeouts in the hangup cause; one-way audio after hold or transfer.
        - Use only the data given. If something is missing or ambiguous, say so instead of guessing. Use Markdown headings and bullet lists; keep it readable for a busy operator.
        TXT;

    public static function context(Cdr $cdr, string $notes): string
    {
        $cdr->loadMissing(['customer:id,name,code', 'vendor:id,name,code', 'trunk:id,name', 'gateway:id,name,label,host,port,transport',
            'attemptLog.trunk:id,name', 'attemptLog.gateway:id,name,label,host,port,transport']);
        $time = fn ($t) => $t?->utc()->format('Y-m-d H:i:s.v').' UTC';
        $reason = $cdr->hangup_cause !== null && isset(Router::REASONS[$cdr->hangup_cause]) ? ' ('.Router::REASONS[$cdr->hangup_cause].')' : '';

        $lines = [
            '# What the operator says',
            trim($notes) !== '' ? trim($notes) : '(No description given: look for anything wrong with the call.)',
            '',
            '# The call record',
            '- Call UUID: '.$cdr->uuid,
            '- Direction: '.$cdr->direction.' ('.match ($cdr->direction) {
                'carrier' => 'a customer sent this call to the switch, which sent it to a carrier',
                'pbx_out' => 'a PBX phone or customer device called out through a carrier',
                'pbx_in' => 'a call in from a carrier to one of the customer\'s DIDs, delivered to their PBX/device',
                'pbx_local' => 'between two phones on this switch\'s PBX',
                default => 'unknown',
            }.')',
            '- Caller: '.($cdr->caller ?? '—').' · Callee as dialled: '.$cdr->callee.' · Destination (routed): '.($cdr->destination ?? '—').($cdr->did ? ' · DID: '.$cdr->did : ''),
            '- Customer: '.($cdr->customer ? "{$cdr->customer->name} ({$cdr->customer->code})" : '—').' · from IP '.($cdr->source_ip ?? '—'),
            '- Carrier that carried it: '.($cdr->vendor ? "{$cdr->vendor->name} ({$cdr->vendor->code})" : '—').($cdr->gateway ? ' via '.self::gateway($cdr->gateway) : ''),
            '- Started: '.$time($cdr->started_at).' · Answered: '.($cdr->answered_at ? $time($cdr->answered_at) : 'not answered').' · Ended: '.($cdr->ended_at ? $time($cdr->ended_at) : '—'),
            '- Billed duration: '.$cdr->billsec.' s · Post-dial delay: '.($cdr->pdd_ms !== null ? $cdr->pdd_ms.' ms' : '—'),
            '- Final SIP code to the customer: '.($cdr->sip_code ?? '—').' · Hangup cause: '.($cdr->hangup_cause ?? '—').$reason,
            '- This switch\'s public IP: '.(config('softswitch.public_ip') ?: 'unknown').' · carrier port '.config('softswitch.carrier_port', 5080).', PBX port '.config('softswitch.pbx_port', 5060),
            '',
            '# Media, customer leg (the switch ↔ the caller)',
            self::media($cdr->media),
        ];

        $lines[] = '';
        $lines[] = '# Carrier attempts';
        if ($cdr->attemptLog->isEmpty()) {
            $lines[] = '(None: the call never went to a carrier.)';
        }
        foreach ($cdr->attemptLog->sortBy('attempt') as $a) {
            /** @var CdrAttempt $a */
            $lines[] = "## Attempt {$a->attempt}: ".($a->trunk->name ?? 'unknown carrier').($a->gateway ? ' via '.self::gateway($a->gateway) : '');
            $lines[] = '- SIP code: '.($a->sip_code ?? '—').' · cause: '.($a->hangup_cause ?? '—').' · PDD: '.($a->pdd_ms !== null ? $a->pdd_ms.' ms' : '—')
                .' · answered: '.($a->answered_at ? 'yes' : 'no');
            $lines[] = '### Media, carrier leg';
            $lines[] = self::media($a->media);
        }

        $lines[] = '';
        $lines[] = '# SIP messages (from the call\'s capture)';
        $pcap = $cdr->pcap_path && Storage::disk('local')->exists($cdr->pcap_path) ? Storage::disk('local')->get($cdr->pcap_path) : null;
        $messages = $pcap !== null ? SipMessages::read($pcap) : [];
        $lines[] = $pcap === null ? '(No capture for this call: captures are off in Settings → Call captures, or it has expired.)'
            : ($messages === [] ? '(The capture has no readable SIP messages: TLS, or empty.)' : SipMessages::text($messages));

        return implode("\n", $lines);
    }

    private static function gateway(object $g): string
    {
        return ($g->label ?: $g->name)." ({$g->host}:{$g->port} ".strtoupper((string) ($g->transport?->value ?? $g->transport)).')';
    }

    /** A leg's media statistics, the counters first and then its SDPs. */
    private static function media(?array $media): string
    {
        if (! $media) {
            return '(No media statistics: the leg never had media, or the call is from before they were recorded.)';
        }
        $counters = array_diff_key($media, ["remote_sdp" => 1, "local_sdp" => 1]);
        ksort($counters);
        $out = implode("\n", array_map(fn ($k, $v) => "- {$k}: {$v}", array_keys($counters), $counters));
        foreach (['remote_sdp' => 'SDP received from the other party', 'local_sdp' => 'SDP this switch sent'] as $key => $title) {
            if (! empty($media[$key])) {
                $out .= "\n- {$title}:\n```\n".trim(str_replace("\r\n", "\n", $media[$key]))."\n```";
            }
        }

        return $out;
    }
}
