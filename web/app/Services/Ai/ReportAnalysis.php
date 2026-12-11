<?php

namespace App\Services\Ai;

/**
 * Settings → Reports → a summary's AI analysis: the period's figures (JSON,
 * totals only: no call records) in, a short Markdown analysis out.
 */
final class ReportAnalysis
{
    public const SYSTEM = <<<'TXT'
        You are reviewing a period report for the operator of Junction, a class 4 (wholesale carrier) softswitch on FreeSWITCH. Customers send calls to the switch, which routes them to carriers by least-cost routing; it also delivers DIDs to customers' PBXs and devices.

        You get the period's figures as JSON. Field notes: "received" = incoming DID calls, "made" = outgoing calls through carriers, ASR = answered ÷ attempted %, ACD = average answered duration. "busy" calls (486/600: the called party was busy) and "missed" calls (487: the caller hung up before an answer) are normal outcomes, not failures or problems. "unknown_customer" attempts come from IP addresses that aren't customers (often SIP scanners). "mostly_short_calls" are customers whose answered calls are mostly under 6 seconds (robocalls, wangiri, bad audio). "traffic_spikes" compare with the previous period of the same length. "carrier_peaks" = the most calls each carrier had up at once (out = to its trunks, in = from it to our DIDs), per hour or per day, with its channel limits (null: none); a peak at or near a limit means calls may have been turned away. Refused reasons: blocked_destination, blocked_number, destination_not_allowed, insufficient_funds, channel_limit, account_inactive, intl_call_cap and intl_spend_cap (the customer's international fraud cap per hour was reached).

        Write the analysis section of the report, in Markdown:
        - "Summary": two or three sentences on how the period went, compared with the previous period.
        - "Problems": anything that needs attention (failures and their likely causes, poor carrier quality, errors), most important first, each with what to do.
        - "Abuse and security": signs of scanning, fraud, abuse or bad customers, with the evidence and what to do (block an IP in Settings → Firewall, check a customer's PBX, lower a limit). Say plainly if there are none.
        - "Recommendations": at most three concrete improvements.
        Use only the figures given; don't invent numbers. Be concise: a busy operator reads this in two minutes. If there was little or no traffic, say so briefly.
        TXT;
}
