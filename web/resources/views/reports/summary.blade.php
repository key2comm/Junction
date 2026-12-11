{{-- Settings → Reports → a summary: saved as the report file and sent as the email (inline styles for email clients). --}}
@php
    $n = fn ($v) => $v === null ? '—' : number_format((float) $v, is_float($v) && fmod((float) $v, 1) !== 0.0 ? 1 : 0);
    $th = 'text-align:left;padding:6px 10px;border-bottom:2px solid #dce1e7;font-size:12px;color:#667382;font-weight:600;';
    $td = 'padding:6px 10px;border-bottom:1px solid #eef0f3;font-size:13px;';
    $tdr = $td.'text-align:right;font-variant-numeric:tabular-nums;';
    $h2 = 'font-size:16px;margin:28px 0 8px;color:#182433;';
    $none = '<p style="color:#667382;font-size:13px;margin:4px 0;">None.</p>';
@endphp
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $schedule->name }} · {{ $periodLabel }}</title>
</head>
<body style="margin:0;padding:24px;background:#f6f8fb;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Arial,sans-serif;color:#182433;">
<div style="max-width:760px;margin:0 auto;background:#fff;border:1px solid #dce1e7;border-radius:8px;padding:24px;">
    <div style="font-size:12px;color:#667382;">{{ config('app.name') }} · {{ $host }}</div>
    <h1 style="font-size:20px;margin:4px 0 2px;">{{ $schedule->name }}</h1>
    <div style="font-size:13px;color:#667382;">{{ $periodLabel }} ({{ $timezone }})</div>

    @isset($data['traffic'])
        @php $t = $data['traffic']; @endphp
        <h2 style="{{ $h2 }}">{{ $sections['traffic'] }}</h2>
        <table role="presentation" style="width:100%;border-collapse:collapse;">
            <tr><td style="{{ $td }}">Total number of calls</td><td style="{{ $tdr }}"><strong>{{ $n($t['calls']) }}</strong>
                @if ($t['change_percent']['calls'] !== null) <span style="color:#667382;">({{ $t['change_percent']['calls'] >= 0 ? '+' : '' }}{{ $t['change_percent']['calls'] }}% on the period before)</span> @endif</td></tr>
            <tr><td style="{{ $td }}">Number of received calls (incoming to DIDs)</td><td style="{{ $tdr }}">{{ $n($t['received']) }}</td></tr>
            <tr><td style="{{ $td }}">Number of calls made (outgoing through carriers)</td><td style="{{ $tdr }}">{{ $n($t['made']) }}</td></tr>
            @if ($t['internal'] > 0)<tr><td style="{{ $td }}">Internal PBX calls</td><td style="{{ $tdr }}">{{ $n($t['internal']) }}</td></tr>@endif
            <tr><td style="{{ $td }}">Total minutes used for calling</td><td style="{{ $tdr }}"><strong>{{ $n($t['minutes']) }}</strong>
                <span style="color:#667382;">({{ $n($t['made_minutes']) }} out, {{ $n($t['received_minutes']) }} in)</span></td></tr>
            <tr><td style="{{ $td }}">Answered (ASR)</td><td style="{{ $tdr }}">{{ $n($t['answered']) }} ({{ $t['asr'] ?? '—' }}%)</td></tr>
            <tr><td style="{{ $td }}">Busy (not counted as failed)</td><td style="{{ $tdr }}">{{ $n($t['busy']) }}</td></tr>
            <tr><td style="{{ $td }}">Missed (caller hung up first; not counted as failed)</td><td style="{{ $tdr }}">{{ $n($t['missed']) }}</td></tr>
            <tr><td style="{{ $td }}">Average call length (ACD)</td><td style="{{ $tdr }}">{{ $t['acd_seconds'] !== null ? gmdate($t['acd_seconds'] >= 3600 ? 'G:i:s' : 'i:s', $t['acd_seconds']) : '—' }}</td></tr>
            <tr><td style="{{ $td }}">Customers with calls</td><td style="{{ $tdr }}">{{ $n($t['active_customers']) }}</td></tr>
        </table>
    @endisset

    @isset($data['top_customers'])
        <h2 style="{{ $h2 }}">{{ $sections['top_customers'] }}</h2>
        @if ($data['top_customers'])
            <table role="presentation" style="width:100%;border-collapse:collapse;">
                <tr><th style="{{ $th }}">Customer</th><th style="{{ $th }}text-align:right;">Calls</th><th style="{{ $th }}text-align:right;">ASR</th><th style="{{ $th }}text-align:right;">Minutes</th></tr>
                @foreach ($data['top_customers'] as $r)
                    <tr><td style="{{ $td }}">{{ $r['customer'] }}</td><td style="{{ $tdr }}">{{ $n($r['calls']) }}</td><td style="{{ $tdr }}">{{ $r['asr'] }}%</td><td style="{{ $tdr }}">{{ $n($r['minutes']) }}</td></tr>
                @endforeach
            </table>
        @else {!! $none !!} @endif
    @endisset

    @isset($data['top_carriers'])
        <h2 style="{{ $h2 }}">{{ $sections['top_carriers'] }}</h2>
        @if ($data['top_carriers'])
            <table role="presentation" style="width:100%;border-collapse:collapse;">
                <tr><th style="{{ $th }}">Carrier</th><th style="{{ $th }}text-align:right;">Answered calls</th><th style="{{ $th }}text-align:right;">Minutes</th></tr>
                @foreach ($data['top_carriers'] as $r)
                    <tr><td style="{{ $td }}">{{ $r['carrier'] }}</td><td style="{{ $tdr }}">{{ $n($r['calls']) }}</td><td style="{{ $tdr }}">{{ $n($r['minutes']) }}</td></tr>
                @endforeach
            </table>
        @else {!! $none !!} @endif
    @endisset

    @isset($data['top_destinations'])
        <h2 style="{{ $h2 }}">{{ $sections['top_destinations'] }}</h2>
        @if ($data['top_destinations'])
            <table role="presentation" style="width:100%;border-collapse:collapse;">
                <tr><th style="{{ $th }}">Destination</th><th style="{{ $th }}text-align:right;">Calls</th><th style="{{ $th }}text-align:right;">Answered</th><th style="{{ $th }}text-align:right;">Minutes</th></tr>
                @foreach ($data['top_destinations'] as $r)
                    <tr><td style="{{ $td }}">{{ $r['destination'] }}</td><td style="{{ $tdr }}">{{ $n($r['calls']) }}</td><td style="{{ $tdr }}">{{ $n($r['answered']) }}</td><td style="{{ $tdr }}">{{ $n($r['minutes']) }}</td></tr>
                @endforeach
            </table>
        @else {!! $none !!} @endif
    @endisset

    @isset($data['busiest_hours'])
        @php $hours = $data['busiest_hours']; $max = max(1, max(array_column($hours['by_hour'], 'calls'))); @endphp
        <h2 style="{{ $h2 }}">{{ $sections['busiest_hours'] }}</h2>
        <p style="font-size:13px;margin:0 0 8px;">Busiest hour: <strong>{{ $hours['busiest_hour'] }}</strong> ({{ $n($hours['busiest_hour_calls']) }} calls).</p>
        <table role="presentation" style="width:100%;border-collapse:collapse;">
            @foreach ($hours['by_hour'] as $h => $r)
                <tr><td style="padding:1px 8px 1px 0;font-size:11px;color:#667382;width:40px;">{{ sprintf('%02d:00', $h) }}</td>
                    <td style="padding:1px 0;"><div style="background:#066fd1;height:9px;border-radius:2px;width:{{ round($r['calls'] * 100 / $max) }}%;min-width:{{ $r['calls'] ? 2 : 0 }}px;"></div></td>
                    <td style="padding:1px 0 1px 8px;font-size:11px;text-align:right;width:60px;">{{ $n($r['calls']) }}</td></tr>
            @endforeach
        </table>
    @endisset

    @isset($data['carrier_peaks'])
        <h2 style="{{ $h2 }}">{{ $sections['carrier_peaks'] }}</h2>
        <p style="font-size:12px;color:#667382;margin:0 0 8px;">The most calls up at once with each carrier: calls out to its trunks (ringing included) and calls in to the DIDs it provides.</p>
        @forelse ($data['carrier_peaks'] as $c)
            @php
                $rows = $c['by_hour'] ?? $c['by_day'];
                $max = max(1, max(array_column($rows, 'peak')));
                $limit = fn ($v) => $v === null ? 'no limit' : 'limit '.$n($v);
            @endphp
            <p style="font-size:13px;margin:14px 0 4px;"><strong>{{ $c['carrier'] }}</strong> peaked at <strong>{{ $n($c['peak']) }}</strong> concurrent calls, {{ $c['peak_at'] }}.
                <span style="color:#667382;">Most out: {{ $n($c['peak_out']) }} ({{ $limit($c['limit_out']) }}) · most in: {{ $n($c['peak_in']) }} ({{ $limit($c['limit_in']) }})</span></p>
            <table role="presentation" style="width:100%;border-collapse:collapse;">
                <tr><th style="{{ $th }}">{{ isset($c['by_hour']) ? 'Hour' : 'Day (busiest hour)' }}</th><th style="{{ $th }}"></th>
                    <th style="{{ $th }}text-align:right;">Peak</th><th style="{{ $th }}text-align:right;">Out</th><th style="{{ $th }}text-align:right;">In</th></tr>
                @foreach ($rows as $r)
                    @continue($r['peak'] === 0 && isset($c['by_hour']))
                    <tr><td style="{{ $td }}white-space:nowrap;">{{ isset($c['by_hour']) ? $r['hour'] : $r['day'].' ('.$r['hour'].')' }}</td>
                        <td style="{{ $td }}width:40%;"><div style="background:#066fd1;height:9px;border-radius:2px;width:{{ round($r['peak'] * 100 / $max) }}%;min-width:{{ $r['peak'] ? 2 : 0 }}px;"></div></td>
                        <td style="{{ $tdr }}"><strong>{{ $n($r['peak']) }}</strong></td><td style="{{ $tdr }}">{{ $n($r['out']) }}</td><td style="{{ $tdr }}">{{ $n($r['in']) }}</td></tr>
                @endforeach
            </table>
        @empty
            {!! $none !!}
        @endforelse
    @endisset

    @isset($data['failures'])
        <h2 style="{{ $h2 }}">{{ $sections['failures'] }}</h2>
        @if ($data['failures']['not_answered'])
            <table role="presentation" style="width:100%;border-collapse:collapse;">
                <tr><th style="{{ $th }}">Why calls weren't answered (busy and missed aside)</th><th style="{{ $th }}">SIP</th><th style="{{ $th }}text-align:right;">Calls</th></tr>
                @foreach ($data['failures']['not_answered'] as $r)
                    <tr><td style="{{ $td }}">{{ $r['cause'] }}@if ($r['meaning'])<br><span style="color:#667382;font-size:12px;">{{ $r['meaning'] }}</span>@endif</td>
                        <td style="{{ $td }}">{{ $r['sip_code'] ?? '—' }}</td><td style="{{ $tdr }}">{{ $n($r['calls']) }}</td></tr>
                @endforeach
            </table>
        @else {!! $none !!} @endif
        @if ($data['failures']['carrier_errors_5xx'])
            <p style="font-size:13px;margin:12px 0 4px;font-weight:600;">Carriers answering with server errors (5xx)</p>
            <table role="presentation" style="width:100%;border-collapse:collapse;">
                @foreach ($data['failures']['carrier_errors_5xx'] as $r)
                    <tr><td style="{{ $td }}">{{ $r['carrier'] }}</td><td style="{{ $td }}">SIP {{ $r['sip_code'] }}</td><td style="{{ $tdr }}">{{ $n($r['attempts']) }} attempts</td></tr>
                @endforeach
            </table>
        @endif
    @endisset

    @isset($data['abuse'])
        @php $a = $data['abuse']; @endphp
        <h2 style="{{ $h2 }}">{{ $sections['abuse'] }}</h2>
        <p style="font-size:13px;margin:0 0 6px;">Calls from addresses that aren't customers (often SIP scanners): <strong>{{ $n($a['unknown_attempts_total']) }}</strong></p>
        @if ($a['unknown_sources'])
            <table role="presentation" style="width:100%;border-collapse:collapse;">
                <tr><th style="{{ $th }}">Source IP</th><th style="{{ $th }}text-align:right;">Attempts</th><th style="{{ $th }}text-align:right;">Numbers tried</th></tr>
                @foreach ($a['unknown_sources'] as $r)
                    <tr><td style="{{ $td }}font-family:monospace;">{{ $r['ip'] }}</td><td style="{{ $tdr }}">{{ $n($r['attempts']) }}</td><td style="{{ $tdr }}">{{ $n($r['numbers_tried']) }}</td></tr>
                @endforeach
            </table>
        @endif
        @foreach ([['refused_by_customer', 'Refused calls by customer'], ['mostly_short_calls', 'Customers with mostly very short calls (under '.\App\Services\SummaryReport::SHORT_CALL_SECONDS.' s)'], ['traffic_spikes', 'Sudden traffic spikes (over 3× the period before)']] as [$key, $title])
            @if ($a[$key])
                <p style="font-size:13px;margin:12px 0 4px;font-weight:600;">{{ $title }}</p>
                <table role="presentation" style="width:100%;border-collapse:collapse;">
                    @foreach ($a[$key] as $r)
                        <tr><td style="{{ $td }}">{{ $r['customer'] }}</td>
                            <td style="{{ $td }}">
                                @if ($key === 'refused_by_customer') {{ $r['reason'] }} @elseif ($key === 'mostly_short_calls') {{ $r['short_percent'] }}% of {{ $n($r['answered']) }} answered calls @else {{ $n($r['calls']) }} calls (was {{ $n($r['previous_period']) }}) @endif
                            </td>
                            <td style="{{ $tdr }}">@if ($key === 'refused_by_customer') {{ $n($r['calls']) }} @endif</td></tr>
                    @endforeach
                </table>
            @endif
        @endforeach
    @endisset

    @isset($data['quality'])
        <h2 style="{{ $h2 }}">{{ $sections['quality'] }}</h2>
        @if ($data['quality'])
            <table role="presentation" style="width:100%;border-collapse:collapse;">
                <tr><th style="{{ $th }}">Carrier (lowest ASR first)</th><th style="{{ $th }}text-align:right;">Attempts</th><th style="{{ $th }}text-align:right;">ASR</th><th style="{{ $th }}text-align:right;">Avg PDD</th></tr>
                @foreach ($data['quality'] as $r)
                    <tr><td style="{{ $td }}">{{ $r['carrier'] }}</td><td style="{{ $tdr }}">{{ $n($r['attempts']) }}</td><td style="{{ $tdr }}">{{ $r['asr'] }}%</td><td style="{{ $tdr }}">{{ $r['avg_pdd_ms'] !== null ? $n($r['avg_pdd_ms']).' ms' : '—' }}</td></tr>
                @endforeach
            </table>
        @else <p style="color:#667382;font-size:13px;margin:4px 0;">No carrier had 20 or more attempts.</p> @endif
    @endisset

    @isset($data['billing'])
        <h2 style="{{ $h2 }}">{{ $sections['billing'] }}</h2>
        @if ($data['billing'])
            <table role="presentation" style="width:100%;border-collapse:collapse;">
                <tr><th style="{{ $th }}">Currency</th><th style="{{ $th }}text-align:right;">Revenue</th><th style="{{ $th }}text-align:right;">Cost</th><th style="{{ $th }}text-align:right;">Margin</th></tr>
                @foreach ($data['billing'] as $r)
                    <tr><td style="{{ $td }}">{{ $r['currency'] }}</td><td style="{{ $tdr }}">{{ number_format($r['revenue'], 2) }}</td><td style="{{ $tdr }}">{{ number_format($r['cost'], 2) }}</td>
                        <td style="{{ $tdr }}color:{{ $r['margin'] < 0 ? '#d63939' : 'inherit' }};"><strong>{{ number_format($r['margin'], 2) }}</strong></td></tr>
                @endforeach
            </table>
        @else {!! $none !!} @endif
    @endisset

    @isset($data['alerts'])
        <h2 style="{{ $h2 }}">{{ $sections['alerts'] }}</h2>
        @if ($data['alerts'])
            <table role="presentation" style="width:100%;border-collapse:collapse;">
                @foreach ($data['alerts'] as $r)
                    <tr><td style="{{ $td }}"><span style="color:{{ $r['severity'] === 'critical' ? '#d63939' : '#f59f00' }};font-weight:600;">{{ ucfirst($r['severity']) }}</span> {{ $r['title'] }}
                        @if ($r['action_taken'])<br><span style="color:#667382;font-size:12px;">{{ $r['action_taken'] }}</span>@endif</td>
                        <td style="{{ $td }}">{{ $r['status'] }}</td></tr>
                @endforeach
            </table>
        @else {!! $none !!} @endif
    @endisset

    @if ($analysis !== null || $aiNote !== null)
        <h2 style="{{ $h2 }}">AI analysis @if ($aiLabel)<span style="font-weight:400;color:#667382;font-size:12px;">({{ $aiLabel }})</span>@endif</h2>
        @if ($analysis !== null)
            {{-- Rendered by CommonMark with raw HTML escaped and unsafe links dropped. --}}
            <div style="font-size:13px;line-height:1.5;">{!! $analysis !!}</div>
        @else
            <p style="font-size:13px;color:#d63939;">{{ $aiNote }}</p>
        @endif
    @endif

    <p style="font-size:11px;color:#667382;margin-top:28px;">Settings → Reports in {{ config('app.name') }}. Figures are from the call records; minutes are answered call time.</p>
</div>
</body>
</html>
