<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Models\AccountIp;
use App\Models\BlockedPrefix;
use App\Models\Cdr;
use App\Models\Endpoint;
use App\Models\ErrorMessage;
use App\Models\Gateway;
use App\Models\PbxDid;
use App\Models\PbxExtension;
use App\Models\PbxIvr;
use App\Models\Rate;
use App\Models\RateDeck;
use App\Models\RoutingPlan;
use App\Models\RoutingPlanRoute;
use App\Models\Trunk;
use App\Services\EndpointSync;
use App\Services\Freeswitch\EventSocket;
use App\Services\Freeswitch\GatewaySync;
use App\Services\Freeswitch\PbxSync;
use App\Services\Router;
use App\Support\Billing;
use App\Support\Settings;
use App\Support\SipWebSocketProbe;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * End-to-end self-test of the live switch, with no external tools.
 *
 * Creates temporary SELFTEST-* accounts, rates, trunks and routes, then has
 * FreeSWITCH place real SIP calls from its loopback-only "selftest" profile
 * (the fake customer) into the carrier profile. They go through the normal
 * routing engine to vendor gateways that point back at the selftest profile
 * (the fake vendor), whose dialplan answers, returns 503 or returns busy
 * depending on the trunk's tech prefix. Each scenario checks the SIP outcome
 * and the CDR the app stored.
 *
 * PBX scenarios: the fake customer account also gets extensions, an IVR and a
 * DID. The selftest profile then acts as a phone (answering the internal
 * profile's digest challenge with the extension's credentials) or as a carrier
 * delivering the DID, and a small WebSocket client registers an extension
 * through nginx (wss://<host>/ws) like the web phone does.
 *
 * Everything is removed afterwards.
 */
class SelfTest extends Command
{
    public const CUSTOMER = 'SELFTEST-C';

    public const VENDOR = 'SELFTEST-V';

    private const TECH = '9999';          // customer tech prefix

    private const DEST = '9901234567';    // test destination (prefix 990)

    private const DID = '99099900011';    // PBX DID of the fake customer (-> IVR 5000)

    // DIDs to PBX/Devices on the fake carrier (its dialplan: 8200... answers, 8486... is busy).
    private const DEVICE_DID = '82000990021';

    private const BUSY_DEVICE_DID = '84860990022';

    // A North American DID saved as 1NXXNXXXXXX, dialled as 10 digits (on-net; the fake carrier answers 5552990...).
    private const NANP_DID = '15552990024';

    // To a device that is never reachable (an unregistered SIP trunk), failing over to the device above.
    private const FAILOVER_DID = '82000990023';

    private const BANNED_DID = '99099900013';    // banned DID: refused with 403

    private const FREE_DID = '99099900014';    // a DID given to no customer: its error message, then 404

    // A tenant of the shared PBX: its device's receiving rules.
    private const TENANT_NUMBER = '14165559999';

    private const TENANT_DOMAIN = 'tenant.selftest.invalid';

    protected $signature = 'softswitch:selftest {--keep : Leave the test data in place afterwards}';

    protected $description = 'Place real test calls through the switch and check routing, failover, limits and billing';

    private array $f = [];

    public function handle(EventSocket $esl, GatewaySync $gateways, PbxSync $pbx, EndpointSync $endpointSync): int
    {
        $ip = config('softswitch.public_ip');
        if (! $ip) {
            $this->error('SOFTSWITCH_PUBLIC_IP is not set.');

            return self::FAILURE;
        }
        $this->cleanup();
        $results = [];
        try {
            $this->fixtures($ip);
            $gateways->sync();
            $pbx->sync();
            $endpointSync->sync();
            $this->waitForGateways($esl);
            $this->waitForPbxUsers($esl);

            $scenarios = [
                'Answered call is rated' => fn () => $this->answered($esl, $ip),
                'Carrier rule changes the number sent' => fn () => $this->carrierRule($esl, $ip),
                'Fails over on 503 to the next carrier' => fn () => $this->failover($esl, $ip),
                'Fails over when a carrier refuses (403)' => fn () => $this->refusedFailover($esl, $ip),
                'Busy is final (no failover)' => fn () => $this->busy($esl, $ip),
                'Unknown customer is refused (403)' => fn () => $this->unknownCustomer($esl, $ip),
                'Blocked destination is refused (403)' => fn () => $this->blocked($esl, $ip),
                'Dialing rules refuse other countries (403)' => fn () => $this->dialingRules($esl, $ip),
                'International cap: a call over it is refused (403)' => fn () => $this->intlCap($esl, $ip),
                'Channel limit: a second call is refused (503)' => fn () => $this->channelLimit($esl, $ip),
                'Burstable lines: a call over the limit uses one, the next is refused (503)' => fn () => $this->burstLines($esl, $ip),
                'Channel limit: a DID call counts with calls out (503)' => fn () => $this->inboundLimit($esl, $ip),
                'Channel limit: a DID call forwarded out counts once' => fn () => $this->forwardCountsOnce($esl, $ip),
                'Bi-directional lines: a DID call is refused while the carrier has a call out (503)' => fn () => $this->carrierLinesIn($esl, $ip),
                'Bi-directional lines: a call out skips a carrier whose lines are full' => fn () => $this->carrierLinesOut($esl, $ip),
                'Bi-directional lines: calls out stay diverted until under the resume point' => fn () => $this->carrierLinesResume($esl, $ip),
                'CPS limit: a call too soon is refused (503)' => fn () => $this->cpsLimit($esl, $ip),
                // Funds checks only apply while the built-in billing is on (Settings → Billing).
                ...(Billing::enabled() ? [
                    'No funds: call refused (402)' => fn () => $this->noFunds($esl, $ip),
                    'Call is cut off when funds run out' => fn () => $this->cutOff($esl, $ip),
                ] : [
                    'Billing off: call with no funds goes through' => fn () => $this->billingOff($esl, $ip),
                ]),
                'PBX: extension registers over WebSocket (wss)' => fn () => $this->pbxWebSocket($esl),
                'PBX: extension calls out through LCR' => fn () => $this->pbxOutbound($esl, $ip),
                'PBX: unanswered extension goes to voicemail' => fn () => $this->pbxVoicemail($esl, $ip),
                'PBX: DID reaches the IVR, key press followed' => fn () => $this->pbxDidIvr($esl, $ip),
                'DID: a banned DID is refused (403)' => fn () => $this->bannedDid($esl, $ip),
                'DID: an unassigned DID plays its error message, then 404' => fn () => $this->freeDid($esl, $ip),
                'PBX/Device: DID delivered to a device' => fn () => $this->deviceDid($esl, $ip),
                'PBX/Device: busy device forwards through LCR' => fn () => $this->deviceBusyForward($esl, $ip),
                'PBX/Device: unreachable device fails over to another' => fn () => $this->deviceFailover($esl, $ip),
                'Device: call via a shared PBX, matched by caller number' => fn () => $this->deviceByNumber($esl, $ip),
                'Device: call via a shared PBX, matched by FROM domain' => fn () => $this->deviceByDomain($esl, $ip),
                'Device: SIP trunk login calls out through LCR' => fn () => $this->deviceTrunk($esl, $ip),
                'On-net: a device trunk login calling one of our DIDs stays on the switch' => fn () => $this->onNetFromDevice($esl, $ip),
                'On-net: an extension calling one of our DIDs stays on the switch' => fn () => $this->onNetFromExtension($esl, $ip),
                'On-net: one of our DIDs dialled as 10 digits stays on the switch' => fn () => $this->onNetTenDigits($esl, $ip),
            ];
            foreach ($scenarios as $name => $scenario) {
                $this->output->write("  {$name} … ");
                try {
                    $detail = $scenario();
                    $results[] = [$name, '<info>PASS</info>', $detail];
                    $this->line('<info>PASS</info>');
                } catch (Throwable $e) {
                    $results[] = [$name, '<error>FAIL</error>', $e->getMessage()];
                    $this->line('<error>FAIL</error>');
                }
            }
        } catch (Throwable $e) {
            $this->error('Self-test could not run: '.$e->getMessage());
            $results[] = ['Setup', '<error>FAIL</error>', $e->getMessage()];
        } finally {
            if (! $this->option('keep')) {
                $this->cleanup();
                try {
                    $gateways->sync();
                    $pbx->sync();
                    $endpointSync->sync();
                } catch (Throwable) {
                    // Leftover gateway and PBX user files are removed by the next sync.
                }
            }
        }

        $this->table(['Scenario', 'Result', 'Detail'], $results);
        $failed = collect($results)->filter(fn ($r) => str_contains($r[1], 'FAIL'))->count();
        $failed ? $this->error("{$failed} scenario(s) failed.") : $this->info('All scenarios passed.');

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    // --- scenarios -------------------------------------------------------

    private function answered(EventSocket $esl, string $ip): string
    {
        $this->routes(['ok']);
        $cdr = $this->placeCall($esl, $ip, self::TECH.self::DEST, hold: 3, expectAnswer: true);

        $this->check($cdr->billsec >= 2 && $cdr->billsec <= 5, "billsec {$cdr->billsec}, expected about 3");
        $this->check($cdr->attempts === 1, "{$cdr->attempts} attempts, expected 1");
        $this->check((int) $cdr->trunk_id === $this->f['trunks']['ok']->id, 'carried by the wrong trunk');
        // Sell 0.06/min, 6/6: billsec rounded up to 6s steps.
        $expected = number_format(ceil(max($cdr->billsec, 1) / 6) * 6 * 0.06 / 60, 6, '.', '');
        $this->check($cdr->sell_cost === $expected, "sell cost {$cdr->sell_cost}, expected {$expected}");
        $this->check(bccomp((string) $cdr->margin(), '0', 6) > 0, 'no margin recorded');

        return "{$cdr->billsec}s, sell {$cdr->sell_cost}, buy {$cdr->buy_cost}";
    }

    /** A carrier rule rewrites the number on the wire: without it the fake carrier wouldn't answer 990…. */
    private function carrierRule(EventSocket $esl, string $ip): string
    {
        $this->routes(['ok']);
        $trunk = $this->f['trunks']['ok'];
        $rule = $trunk->carrierRules()->create(['name' => 'Selftest', 'cut_digits' => '990', 'add_digits' => '8200990']);
        $trunk->forceFill(['tech_prefix' => ''])->saveQuietly();
        try {
            $sent = app(Router::class)->route($this->f['customer']->fresh(), self::DEST)['attempts'][0]['dial_number'] ?? null;
            $this->check($sent === '82009901234567', "routing engine would send {$sent}, expected 82009901234567");
            $cdr = $this->placeCall($esl, $ip, self::TECH.self::DEST, hold: 1, expectAnswer: true);
            $this->check((int) $cdr->trunk_id === $trunk->id, 'carried by the wrong trunk');
        } finally {
            $rule->delete();
            $trunk->forceFill(['tech_prefix' => '8200'])->saveQuietly();
        }

        return self::DEST." sent as {$sent}, answered";
    }

    private function failover(EventSocket $esl, string $ip): string
    {
        $this->routes(['503', 'ok']); // 503 is cheapest, so it is tried first
        $plan = array_map(fn ($a) => $a['gateways'][0]['name'], app(Router::class)->route($this->f['customer']->fresh(), self::DEST)['attempts']);
        $this->check($plan === ['selftest-503', 'selftest-ok'], 'routing engine planned '.json_encode($plan).', expected [selftest-503, selftest-ok]');
        $cdr = $this->placeCall($esl, $ip, self::TECH.self::DEST, hold: 2, expectAnswer: true);

        $codes = $cdr->attemptLog()->orderBy('attempt')->pluck('sip_code')->all();
        $this->check($codes === [503, 200], 'attempt SIP codes '.json_encode($codes).', expected [503,200]');
        $this->check((int) $cdr->trunk_id === $this->f['trunks']['ok']->id, 'not carried by the second carrier');

        return 'attempts: 503 → 200';
    }

    private function refusedFailover(EventSocket $esl, string $ip): string
    {
        $this->routes(['403', 'ok']); // the refusing carrier is cheaper, so it is tried first
        $cdr = $this->placeCall($esl, $ip, self::TECH.self::DEST, hold: 2, expectAnswer: true);

        $codes = $cdr->attemptLog()->orderBy('attempt')->pluck('sip_code')->all();
        $this->check($codes === [403, 200], 'attempt SIP codes '.json_encode($codes).', expected [403,200]');
        $this->check((int) $cdr->trunk_id === $this->f['trunks']['ok']->id, 'not carried by the second carrier');

        return 'attempts: 403 → 200';
    }

    private function busy(EventSocket $esl, string $ip): string
    {
        $this->routes(['busy', 'ok']); // busy is cheaper than ok
        $cdr = $this->placeCall($esl, $ip, self::TECH.self::DEST, hold: 0, expectAnswer: false);

        $codes = $cdr->attemptLog()->orderBy('attempt')->pluck('sip_code')->all();
        $this->check($codes === [486], 'attempt SIP codes '.json_encode($codes).', expected [486] only');
        $this->check($cdr->billsec === 0 && $cdr->sell_cost === '0.000000', 'an unanswered call was billed');

        return 'customer got busy; next carrier not tried';
    }

    /** One call at a time: a second call while the first is up is refused (counted by Kamailio, when it's in use, and by FreeSWITCH). */
    private function channelLimit(EventSocket $esl, string $ip): string
    {
        $this->routes(['ok']);
        $customer = $this->f['customer'];
        $customer->forceFill(['max_channels' => 1])->saveQuietly();
        $second = null;
        try {
            $this->placeCall($esl, $ip, self::TECH.self::DEST, hold: 2, expectAnswer: true,
                during: function () use ($esl, $ip, &$second) {
                    $second = $this->placeCall($esl, $ip, self::TECH.self::DEST, hold: 0, expectAnswer: false);
                });
        } finally {
            $customer->forceFill(['max_channels' => null])->saveQuietly();
        }

        $this->check($second?->hangup_cause === 'channel_limit', 'second call: reason '.($second?->hangup_cause ?? 'none'));
        $this->check($second->sip_code === 503, "second call: SIP {$second->sip_code}");

        return 'second call refused: 503, reason channel_limit';
    }

    /** One call + one burstable line: a second call goes through, a third is refused. */
    private function burstLines(EventSocket $esl, string $ip): string
    {
        $this->routes(['ok']);
        $customer = $this->f['customer'];
        $customer->forceFill(['max_channels' => 1, 'burst_channels' => 1])->saveQuietly();
        $third = null;
        try {
            $this->placeCall($esl, $ip, self::TECH.self::DEST, hold: 2, expectAnswer: true,
                during: function () use ($esl, $ip, &$third) {
                    $this->placeCall($esl, $ip, self::TECH.self::DEST, hold: 2, expectAnswer: true,
                        during: function () use ($esl, $ip, &$third) {
                            $third = $this->placeCall($esl, $ip, self::TECH.self::DEST, hold: 0, expectAnswer: false);
                        });
                });
        } finally {
            $customer->forceFill(['max_channels' => null, 'burst_channels' => 0])->saveQuietly();
        }

        $this->check($third?->hangup_cause === 'channel_limit', 'third call: reason '.($third?->hangup_cause ?? 'none'));
        $this->check($third->sip_code === 503, "third call: SIP {$third->sip_code}");

        return 'second call on the burstable line; third refused: 503, reason channel_limit';
    }

    /** One call at a time, in and out together: a call to the customer's DID while it has a call out is refused. */
    private function inboundLimit(EventSocket $esl, string $ip): string
    {
        $this->routes(['ok']);
        $customer = $this->f['customer'];
        $customer->forceFill(['max_channels' => 1])->saveQuietly();
        $in = null;
        try {
            $this->placeCall($esl, $ip, self::TECH.self::DEST, hold: 2, expectAnswer: true,
                during: function () use ($esl, $ip, &$in) {
                    $answered = $this->messageAnswered('channel_limit');
                    $in = $this->placeCall($esl, $ip, self::DID, hold: 30, expectAnswer: $answered, expectRemoteHangup: $answered);
                });
        } finally {
            $customer->forceFill(['max_channels' => null])->saveQuietly();
        }

        $this->check($in?->direction === 'pbx_in', 'DID call: direction '.($in?->direction ?? 'none'));
        $this->check($in?->hangup_cause === 'channel_limit', 'DID call: reason '.($in?->hangup_cause ?? 'none'));
        $this->check($in->sip_code === 503, "DID call: SIP {$in->sip_code}");

        return 'DID call refused while a call was out: 503, reason channel_limit';
    }

    /** One call at a time: a DID call a device forwards out through LCR is still one call, not two. */
    private function forwardCountsOnce(EventSocket $esl, string $ip): string
    {
        $this->routes(['ok']);
        $customer = $this->f['customer'];
        $customer->forceFill(['max_channels' => 1])->saveQuietly();
        try {
            $cdr = $this->placeCall($esl, $ip, self::BUSY_DEVICE_DID, hold: 2, expectAnswer: true);
        } finally {
            $customer->forceFill(['max_channels' => null])->saveQuietly();
        }

        $this->check($cdr->direction === 'pbx_out', "direction {$cdr->direction}, expected pbx_out (forwarded)");
        $this->check($cdr->hangup_cause !== 'channel_limit', 'the forward was refused by the channel limit');

        return 'forwarded with a limit of 1';
    }

    /** The carrier's settings are on its first trunk (its routing record). */
    private function carrierRecord(): Trunk
    {
        return Trunk::query()->where('account_id', $this->f['vendor']->id)->orderBy('id')->firstOrFail();
    }

    /** Sets the self-test carrier's bi-directional lines; none with null. */
    private function carrierLines(?int $total, int $divert = 100, int $resume = 50): Trunk
    {
        $record = $this->carrierRecord();
        $record->forceFill(['max_total' => $total, 'divert_at_pct' => $divert, 'resume_below_pct' => $resume])->saveQuietly();
        if ($total === null) {
            DB::table('carrier_overflows')->where('account_id', $this->f['vendor']->id)->delete();
        }

        return $record;
    }

    private function diverting(): bool
    {
        return DB::table('carrier_overflows')->where('account_id', $this->f['vendor']->id)->where('direction', 'out')->where('active', true)->exists();
    }

    /** One bi-directional line on the self-test carrier: a call to its DID while a call out is up is refused. */
    private function carrierLinesIn(EventSocket $esl, string $ip): string
    {
        $this->routes(['ok']);
        $this->carrierLines(1);
        $in = null;
        try {
            $this->placeCall($esl, $ip, self::TECH.self::DEST, hold: 2, expectAnswer: true,
                during: function () use ($esl, $ip, &$in) {
                    $answered = $this->messageAnswered('channel_limit');
                    $in = $this->placeCall($esl, $ip, self::DID, hold: 30, expectAnswer: $answered, expectRemoteHangup: $answered);
                });
            $saved = DB::table('carrier_overflows')->where('account_id', $this->f['vendor']->id)->where('direction', 'in')->exists();
        } finally {
            $this->carrierLines(null);
        }

        $this->check($in?->direction === 'pbx_in', 'DID call: direction '.($in?->direction ?? 'none'));
        $this->check($in?->hangup_cause === 'channel_limit', 'DID call: reason '.($in?->hangup_cause ?? 'none'));
        $this->check($in->sip_code === 503, "DID call: SIP {$in->sip_code}");
        $this->check($saved, 'the refused call in was not saved for the alert');

        return 'DID call refused while the carrier had a call out: 503; saved for the alert';
    }

    /** One bi-directional line, taken by a DID call: calls out are diverted from that carrier. */
    private function carrierLinesOut(EventSocket $esl, string $ip): string
    {
        $this->routes(['ok']);
        $this->carrierLines(1);
        $out = null;
        try {
            // The DID's IVR keeps the call up while the call out is tried.
            $this->placeCall($esl, $ip, self::DID, hold: 3, expectAnswer: true,
                during: function () use ($esl, $ip, &$out) {
                    $out = $this->placeCall($esl, $ip, self::TECH.self::DEST, hold: 0, expectAnswer: false);
                });
            $diverting = $this->diverting();
        } finally {
            $this->carrierLines(null);
        }

        $this->check($out !== null && $out->attemptLog()->count() === 0, 'the call out was sent to the full carrier');
        $this->check($diverting, 'the carrier was not marked as diverting');

        return 'call out not sent to the full carrier (no other carrier here, so refused); diverting';
    }

    /** 4 lines, diverting from 50% (2) until under 25% (1): with a DID call up (25%) still diverted; once it ends, back to normal. */
    private function carrierLinesResume(EventSocket $esl, string $ip): string
    {
        $this->routes(['ok']);
        $this->carrierLines(4, divert: 50, resume: 25);
        DB::select("SELECT softswitch_carrier_full(?, 'out', 2)", [$this->f['vendor']->id]);
        $held = null;
        try {
            $this->placeCall($esl, $ip, self::DID, hold: 3, expectAnswer: true,
                during: function () use ($esl, $ip, &$held) {
                    $held = $this->placeCall($esl, $ip, self::TECH.self::DEST, hold: 0, expectAnswer: false);
                });
            $stillDiverting = $this->diverting();
            $after = $this->placeCall($esl, $ip, self::TECH.self::DEST, hold: 1, expectAnswer: true);
            $diverting = $this->diverting();
        } finally {
            $this->carrierLines(null);
        }

        $this->check($held !== null && $held->attemptLog()->count() === 0, 'at 1 of 4 lines (25%) the call out was not diverted');
        $this->check($stillDiverting, 'diverting stopped too soon');
        $this->check((int) $after->trunk_id === $this->f['trunks']['ok']->id, 'after the DID call: not carried by the carrier');
        $this->check(! $diverting, 'still diverting at 0 of 4 lines');

        return 'still diverted at 25%; back to normal at 0%';
    }

    /** One call per 10 seconds: a second call right after the first is refused. */
    private function cpsLimit(EventSocket $esl, string $ip): string
    {
        $this->routes(['ok']);
        $customer = $this->f['customer'];
        $customer->forceFill(['max_cps' => 0.1])->saveQuietly();
        try {
            $this->placeCall($esl, $ip, self::TECH.self::DEST, hold: 1, expectAnswer: true);
            $cdr = $this->placeCall($esl, $ip, self::TECH.self::DEST, hold: 0, expectAnswer: false);
        } finally {
            $customer->forceFill(['max_cps' => null])->saveQuietly();
        }

        $this->check($cdr->hangup_cause === 'cps_limit', "reason {$cdr->hangup_cause}");
        $this->check($cdr->sip_code === 503, "SIP {$cdr->sip_code}");

        return 'call too soon refused: 503, reason cps_limit';
    }

    private function unknownCustomer(EventSocket $esl, string $ip): string
    {
        $this->routes(['ok']);
        $cdr = $this->placeCall($esl, $ip, self::DEST, hold: 0, expectAnswer: false, customer: false); // no tech prefix

        $this->check($cdr->hangup_cause === 'unknown_customer', "reason {$cdr->hangup_cause}");
        $this->check($cdr->sip_code === 403, "SIP {$cdr->sip_code}");

        return '403, reason unknown_customer';
    }

    private function blocked(EventSocket $esl, string $ip): string
    {
        $this->routes(['ok']);
        $block = BlockedPrefix::create(['account_id' => $this->f['customer']->id, 'prefix' => '9901', 'reason' => 'selftest']);
        try {
            $cdr = $this->placeCall($esl, $ip, self::TECH.self::DEST, hold: 0, expectAnswer: false);
        } finally {
            $block->delete();
        }
        $this->check($cdr->hangup_cause === 'blocked_destination', "reason {$cdr->hangup_cause}");
        $this->check($cdr->sip_code === 403, "SIP {$cdr->sip_code}");

        return '403, reason blocked_destination';
    }

    private function dialingRules(EventSocket $esl, string $ip): string
    {
        $this->routes(['ok']);
        // The test number (990...) is in no country, so Canada/USA only refuses it.
        $customer = $this->f['customer'];
        $customer->update(['dialing_scope' => 'nanp']);
        try {
            // Settings → Error messages: its message may play on an answered call first.
            $answered = $this->messageAnswered('destination_not_allowed');
            $cdr = $this->placeCall($esl, $ip, self::TECH.self::DEST, hold: 30, expectAnswer: $answered, expectRemoteHangup: $answered);
        } finally {
            $customer->update(['dialing_scope' => 'international']);
        }
        $this->check($cdr->answered_at === null && $cdr->billsec === 0 && bccomp((string) ($cdr->sell_cost ?? '0'), '0', 6) === 0,
            'the refused call was recorded as answered or billed');
        $this->check($cdr->hangup_cause === 'destination_not_allowed', "reason {$cdr->hangup_cause}");
        $this->check($cdr->sip_code === 403, "SIP {$cdr->sip_code}");
        $this->check($cdr->attempts === 0, 'a carrier was tried');

        return '403, reason destination_not_allowed';
    }

    private function intlCap(EventSocket $esl, string $ip): string
    {
        $this->routes(['ok']);
        // The test number (990...) is in no country, so it counts as international.
        $customer = $this->f['customer'];
        DB::table('intl_cap_calls')->where('account_id', $customer->id)->delete();
        $customer->forceFill(['intl_max_calls_hour' => 1])->saveQuietly();
        try {
            $first = $this->placeCall($esl, $ip, self::TECH.self::DEST, hold: 1, expectAnswer: true);
            $second = $this->placeCall($esl, $ip, self::TECH.self::DEST, hold: 0, expectAnswer: false);
            $spent = DB::table('intl_cap_calls')->where('uuid', $first->uuid)->value('spent');
        } finally {
            $customer->forceFill(['intl_max_calls_hour' => null])->saveQuietly();
            DB::table('intl_cap_calls')->where('account_id', $customer->id)->delete();
        }
        $this->check($spent !== null && bccomp((string) $spent, (string) $first->sell_cost, 6) === 0,
            "the first call counts {$spent}, its sell cost is {$first->sell_cost}");
        $this->check($second->hangup_cause === 'intl_call_cap', "reason {$second->hangup_cause}");
        $this->check($second->sip_code === 403, "SIP {$second->sip_code}");
        $this->check($second->attempts === 0, 'a carrier was tried');

        return "first call counted at {$first->sell_cost}; second: 403, reason intl_call_cap";
    }

    private function noFunds(EventSocket $esl, string $ip): string
    {
        $this->routes(['ok']);
        // Less than one 6s increment (0.006) beyond what earlier calls already used.
        $unposted = (string) Cdr::query()->where('customer_account_id', $this->f['customer']->id)
            ->whereNull('posted_at')->sum('sell_cost');
        $this->f['customer']->update(['credit_limit' => bcadd($unposted, '0.001', 6)]);
        $cdr = $this->placeCall($esl, $ip, self::TECH.self::DEST, hold: 0, expectAnswer: false);

        $this->check($cdr->hangup_cause === 'insufficient_funds', "reason {$cdr->hangup_cause}");
        $this->check($cdr->sip_code === 402, "SIP {$cdr->sip_code}");

        return '402, reason insufficient_funds';
    }

    private function billingOff(EventSocket $esl, string $ip): string
    {
        $this->routes(['ok']);
        // Far below zero with no credit: refused if the switch were checking funds.
        DB::table('accounts')->where('id', $this->f['customer']->id)->update(['balance' => '-1000', 'credit_limit' => 0]);
        $cdr = $this->placeCall($esl, $ip, self::TECH.self::DEST, hold: 3, expectAnswer: true);

        $this->check($cdr->billsec > 0, "billsec {$cdr->billsec}");
        $this->check($cdr->sell_cost !== null, 'not rated');

        return "answered with a balance of -1000, rated {$cdr->sell_cost}";
    }

    private function cutOff(EventSocket $esl, string $ip): string
    {
        $this->routes(['ok']);
        // Exactly 12 seconds of credit at 0.06/min (two 6s increments) on top of
        // the earlier scenarios' usage, which isn't posted yet but already counts.
        $unposted = (string) Cdr::query()->where('customer_account_id', $this->f['customer']->id)
            ->whereNull('posted_at')->sum('sell_cost');
        $this->f['customer']->update(['credit_limit' => bcadd($unposted, '0.012', 6)]);
        $cdr = $this->placeCall($esl, $ip, self::TECH.self::DEST, hold: 25, expectAnswer: true, expectRemoteHangup: true);

        $this->check($cdr->billsec >= 11 && $cdr->billsec <= 13, "billsec {$cdr->billsec}, expected 12");
        $this->check($cdr->sell_cost === '0.012000', "sell cost {$cdr->sell_cost}, expected 0.012000");

        return "hung up by the switch after {$cdr->billsec}s, cost {$cdr->sell_cost}";
    }

    private function pbxWebSocket(EventSocket $esl): string
    {
        $ext = $this->f['extensions']['1001'];
        $client = new SipWebSocketProbe($this->wsHost());
        try {
            $code = $client->register($ext->sip_username, $ext->sip_password, 60);
            $this->check($code === 200, "REGISTER over wss://{$this->wsHost()}/ws got {$code}, expected 200");
            $reg = $esl->api("sofia status profile internal reg {$ext->sip_username}");
            $this->check(str_contains($reg, $ext->sip_username) && str_contains(strtolower($reg), 'transport=ws'), 'FreeSWITCH does not list the WebSocket registration');
            $intruder = new SipWebSocketProbe($this->wsHost());
            $bad = $intruder->register($ext->sip_username, 'wrong-password-123', 60);
            $intruder->close();
            $this->check($bad === 403 || $bad === 401, "a wrong password got {$bad}, expected 401/403");
        } finally {
            $client->register($ext->sip_username, $ext->sip_password, 0); // unregister
            $client->close();
        }

        return "registered via wss://{$this->wsHost()}/ws; wrong password refused";
    }

    private function pbxOutbound(EventSocket $esl, string $ip): string
    {
        $this->routes(['ok']);
        $cdr = $this->placeCall($esl, $ip, self::DEST, hold: 3, expectAnswer: true, phone: $this->f['extensions']['1001']);

        $this->check($cdr->callee === self::DEST, "the switch saw {$cdr->callee}, expected ".self::DEST);
        $this->check($cdr->direction === 'pbx_out', "direction {$cdr->direction}, expected pbx_out");
        $this->check((int) $cdr->trunk_id === $this->f['trunks']['ok']->id, 'carried by the wrong trunk');
        $this->check(bccomp((string) $cdr->sell_cost, '0', 6) > 0, 'the call was not billed');

        return "{$cdr->billsec}s via selftest-ok, sell {$cdr->sell_cost}";
    }

    private function pbxVoicemail(EventSocket $esl, string $ip): string
    {
        // 1002 has no phone registered: the PBX answers with its voicemail.
        $cdr = $this->placeCall($esl, $ip, '1002', hold: 2, expectAnswer: true, phone: $this->f['extensions']['1001']);

        $this->check($cdr->callee === '1002', "the switch saw {$cdr->callee}, expected 1002");
        $this->check($cdr->direction === 'pbx_local', "direction {$cdr->direction}, expected pbx_local");
        $this->check($cdr->answered_at !== null && $cdr->sell_cost === null, 'expected an answered, unbilled call');

        return 'answered by voicemail of 1002';
    }

    private function pbxDidIvr(EventSocket $esl, string $ip): string
    {
        // Key 9 hangs up. Without it the IVR would repeat for ~8s first.
        $cdr = $this->placeCall($esl, $ip, self::DID, hold: 5, expectAnswer: true, expectRemoteHangup: true,
            during: function (string $uuid) use ($esl) {
                usleep(1_500_000);
                $esl->api("uuid_send_dtmf {$uuid} 9");
            });

        $this->check($cdr->callee === self::DID, "the switch saw {$cdr->callee}, expected ".self::DID);
        $this->check($cdr->direction === 'pbx_in', "direction {$cdr->direction}, expected pbx_in");
        $this->check($cdr->sell_cost === null, 'an inbound DID call was billed');

        return 'IVR answered the DID and hung up on key 9';
    }

    private function bannedDid(EventSocket $esl, string $ip): string
    {
        $answered = $this->messageAnswered('did_banned');
        $cdr = $this->placeCall($esl, $ip, self::BANNED_DID, hold: 30, expectAnswer: $answered, expectRemoteHangup: $answered);

        $this->check($cdr->sip_code === 403, "SIP {$cdr->sip_code}, expected 403");
        $this->check($cdr->hangup_cause === 'did_banned', "reason {$cdr->hangup_cause}, expected did_banned");

        return '403, reason did_banned';
    }

    private function freeDid(EventSocket $esl, string $ip): string
    {
        $answered = $this->messageAnswered('did_unassigned');
        $cdr = $this->placeCall($esl, $ip, self::FREE_DID, hold: 30, expectAnswer: $answered, expectRemoteHangup: $answered, customer: false);

        $this->check($cdr->sip_code === 404, "SIP {$cdr->sip_code}, expected 404");
        $this->check($cdr->hangup_cause === 'did_unassigned', "reason {$cdr->hangup_cause}, expected did_unassigned");
        // Recorded as refused, even when the message played on an answered call.
        $this->check($cdr->answered_at === null && $cdr->billsec === 0, 'the call was recorded as answered');
        if ((ErrorMessage::query()->find('did_unassigned')->mode ?? 'builtin') === 'off') {
            return '404, reason did_unassigned (its error message is off)';
        }
        // Settings → Error messages: the built-in message is about 4 seconds.
        $seconds = $cdr->started_at && $cdr->ended_at ? (int) $cdr->started_at->diffInSeconds($cdr->ended_at) : 0;
        $this->check($cdr->pdd_ms !== null && $seconds >= 2, "no message played ({$seconds}s)");

        return $answered
            ? "answered, message played, hung up after {$seconds}s; recorded as refused: 404, reason did_unassigned"
            : "message played ({$seconds}s of early media), then 404, reason did_unassigned";
    }

    /** Settings → Error messages: does a refusal for this reason answer the call to play its message? */
    private function messageAnswered(string $reason): bool
    {
        return (bool) Settings::get(ErrorMessage::ANSWER, true)
            && (ErrorMessage::query()->find($reason)->mode ?? 'builtin') !== 'off';
    }

    private function deviceDid(EventSocket $esl, string $ip): string
    {
        $cdr = $this->placeCall($esl, $ip, self::DEVICE_DID, hold: 3, expectAnswer: true);

        $this->check($cdr->direction === 'pbx_in', "direction {$cdr->direction}, expected pbx_in");
        $this->check((int) $cdr->endpoint_id === $this->f['endpoints']['device']->id, 'the CDR does not name the device');
        $this->check($cdr->billsec >= 2, "billsec {$cdr->billsec}, expected about 3");
        $this->check($cdr->sell_cost === null, 'an inbound DID call was billed');

        return "{$cdr->billsec}s, answered by the device";
    }

    private function deviceBusyForward(EventSocket $esl, string $ip): string
    {
        $this->routes(['ok']);
        $cdr = $this->placeCall($esl, $ip, self::BUSY_DEVICE_DID, hold: 3, expectAnswer: true);

        $this->check($cdr->direction === 'pbx_out', "direction {$cdr->direction}, expected pbx_out (forwarded)");
        $this->check((int) $cdr->endpoint_id === $this->f['endpoints']['busy']->id, 'the CDR does not name the device');
        $this->check($cdr->destination === self::DEST, "forwarded to {$cdr->destination}, expected ".self::DEST);
        $this->check((int) $cdr->trunk_id === $this->f['trunks']['ok']->id, 'the forward was not carried by the LCR trunk');
        $this->check(bccomp((string) $cdr->sell_cost, '0', 6) > 0, 'the forward was not billed');
        $this->check($cdr->caller === '15550001000', "caller {$cdr->caller}, expected the original caller");

        return "busy → forwarded to ".self::DEST.", sell {$cdr->sell_cost}";
    }

    private function deviceFailover(EventSocket $esl, string $ip): string
    {
        $cdr = $this->placeCall($esl, $ip, self::FAILOVER_DID, hold: 2, expectAnswer: true);

        $this->check($cdr->direction === 'pbx_in', "direction {$cdr->direction}, expected pbx_in");
        // The CDR names the device that took the call: the failover.
        $this->check((int) $cdr->endpoint_id === $this->f['endpoints']['device']->id, 'not answered by the failover device');

        return "{$this->f['endpoints']['unreachable']->name} → failed over to {$this->f['endpoints']['device']->name}, answered, {$cdr->billsec}s";
    }

    private function deviceByNumber(EventSocket $esl, string $ip): string
    {
        $this->routes(['ok']);
        $cdr = $this->placeCall($esl, $ip, self::DEST, hold: 3, expectAnswer: true, caller: self::TENANT_NUMBER);

        $this->check((int) $cdr->endpoint_id === $this->f['endpoints']['office']->id, 'not recognised as the device');
        $this->check((int) $cdr->trunk_id === $this->f['trunks']['ok']->id, 'not carried by the LCR trunk');
        $this->check(bccomp((string) $cdr->sell_cost, '0', 6) > 0, 'the call was not billed');

        return "caller {$cdr->caller} → device, {$cdr->billsec}s, sell {$cdr->sell_cost}";
    }

    private function deviceByDomain(EventSocket $esl, string $ip): string
    {
        $this->routes(['ok']);
        $cdr = $this->placeCall($esl, $ip, self::DEST, hold: 3, expectAnswer: true, caller: '100', fromHost: self::TENANT_DOMAIN);

        $this->check((int) $cdr->endpoint_id === $this->f['endpoints']['office']->id, 'not recognised as the device');
        $this->check((int) $cdr->trunk_id === $this->f['trunks']['ok']->id, 'not carried by the LCR trunk');

        return '100@'.self::TENANT_DOMAIN." → device, {$cdr->billsec}s";
    }

    private function deviceTrunk(EventSocket $esl, string $ip): string
    {
        $this->routes(['ok']);
        $trunk = $this->f['endpoints']['trunk'];
        $cdr = $this->placeCall($esl, $ip, self::DEST, hold: 3, expectAnswer: true, login: [$trunk->sip_username, $trunk->sip_password, '15550002000']);

        $this->check($cdr->direction === 'pbx_out', "direction {$cdr->direction}, expected pbx_out");
        $this->check((int) $cdr->endpoint_id === $trunk->id, 'the CDR does not name the trunk device');
        $this->check((int) $cdr->trunk_id === $this->f['trunks']['ok']->id, 'not carried by the LCR trunk');
        $this->check(bccomp((string) $cdr->sell_cost, '0', 6) > 0, 'the call was not billed');

        return "authenticated as {$trunk->sip_username}, {$cdr->billsec}s, sell {$cdr->sell_cost}";
    }

    /** A call to a number that is one of our DIDs goes to it, free, and never to a carrier. */
    private function onNetChecks(Cdr $cdr, string $who, string $did = self::DEVICE_DID): string
    {
        $this->check($cdr->direction === 'pbx_local', "direction {$cdr->direction}, expected pbx_local (on the switch)");
        $this->check($cdr->trunk_id === null, 'the call was sent to a carrier');
        $this->check($cdr->sell_cost === null, 'a call between our own numbers was billed');
        $this->check($cdr->did === $did, "DID {$cdr->did}, expected {$did}");
        $this->check((int) $cdr->endpoint_id === $this->f['endpoints']['device']->id, 'not answered by the DID\'s device');
        $this->check($cdr->billsec >= 2, "billsec {$cdr->billsec}, expected about 3");

        return "{$who} → {$cdr->did}: delivered to the device, {$cdr->billsec}s, no carrier, not billed";
    }

    private function onNetFromDevice(EventSocket $esl, string $ip): string
    {
        $this->routes(['ok']); // a route is available: it still must not be used
        $trunk = $this->f['endpoints']['trunk'];
        $cdr = $this->placeCall($esl, $ip, self::DEVICE_DID, hold: 3, expectAnswer: true, login: [$trunk->sip_username, $trunk->sip_password, '15550002000']);

        return $this->onNetChecks($cdr, $trunk->sip_username);
    }

    private function onNetFromExtension(EventSocket $esl, string $ip): string
    {
        $this->routes(['ok']);
        $cdr = $this->placeCall($esl, $ip, self::DEVICE_DID, hold: 3, expectAnswer: true, phone: $this->f['extensions']['1001']);

        return $this->onNetChecks($cdr, 'extension 1001');
    }

    private function onNetTenDigits(EventSocket $esl, string $ip): string
    {
        $this->routes(['ok']);
        $cdr = $this->placeCall($esl, $ip, substr(self::NANP_DID, 1), hold: 3, expectAnswer: true, phone: $this->f['extensions']['1001']);

        return $this->onNetChecks($cdr, 'extension 1001 dialling '.substr(self::NANP_DID, 1), self::NANP_DID);
    }

    // --- helpers ---------------------------------------------------------

    /**
     * Place a call from the fake customer and return the CDR the app stored.
     */
    private function placeCall(EventSocket $esl, string $ip, string $number, int $hold, bool $expectAnswer,
        bool $expectRemoteHangup = false, bool $customer = true, ?PbxExtension $phone = null, ?Closure $during = null,
        ?string $caller = null, ?string $fromHost = null, ?array $login = null): Cdr
    {
        $before = (int) Cdr::query()->max('id');
        // Our own Call-ID, so we read this call's CDR and not a late one from the call before.
        $callId = bin2hex(random_bytes(12)).'@selftest';
        // A SIP login: a PBX phone's, or a device's trunk ([username, password, caller]).
        $login ??= $phone ? [$phone->sip_username, $phone->sip_password, $phone->extension] : null;
        // As a carrier (carrier profile), or with a login (internal profile, digest auth).
        $port = $login ? (int) config('softswitch.pbx_port') : (int) config('softswitch.carrier_port');
        $vars = $login
            ? "origination_caller_id_number={$login[2]},sip_auth_username={$login[0]},sip_auth_password={$login[1]},"
            : 'origination_caller_id_number='.($caller ?? '15550001000').',';
        $vars .= "sip_outgoing_call_id={$callId},";
        if ($fromHost) {
            // The whole From header (the From domain is what the receiving rule matches).
            $vars .= 'sip_invite_from_uri=<sip:'.($caller ?? '15550001000')."@{$fromHost}>,";
        }
        // Phones address the switch by its hostname (which becomes the digest realm),
        // while the INVITE itself is sent to our IP.
        if ($login) {
            $vars .= "sip_invite_req_uri=sip:{$number}@{$this->wsHost()},sip_invite_to_uri=<sip:{$number}@{$this->wsHost()}>,";
        }
        // ...and routed to our IP (sip_route_uri) whatever the hostname resolves to, so the test checks
        // this server even when DNS points elsewhere (e.g. a backup just promoted, before DNS moves).
        if ($login) {
            $vars .= "sip_route_uri=sip:{$ip}:{$port},";
        }
        $reply = trim($esl->api(
            "originate {{$vars}originate_timeout=20,ignore_early_media=true,absolute_codec_string=PCMU}"
            ."sofia/selftest/{$number}@{$ip}:{$port} &park",
            30,
        ));

        $answered = str_starts_with($reply, '+OK');
        $this->check($answered === $expectAnswer, $expectAnswer ? "call not answered ({$reply})" : "call was answered ({$reply})");

        if ($answered) {
            $uuid = trim(substr($reply, 3));
            $deadline = microtime(true) + $hold;
            if ($during) {
                $during($uuid);
            }
            while (microtime(true) < $deadline && str_contains($esl->api("uuid_exists {$uuid}"), 'true')) {
                usleep(250_000);
            }
            $stillUp = str_contains($esl->api("uuid_exists {$uuid}"), 'true');
            if ($expectRemoteHangup) {
                $this->check(! $stillUp, "the switch did not hang up within {$hold}s");
            }
            if ($stillUp) {
                $esl->api("uuid_kill {$uuid}");
            }
        }

        // The CDR arrives a moment after hangup (mod_xml_cdr -> /internal/freeswitch/cdr).
        // Matched by Call-ID; calls whose CDR is for another leg (e.g. a PBX phone's) fall back to the newest.
        $byCallId = fn () => Cdr::query()->where('id', '>', $before)->where('sip_call_id', $callId)->latest('id')->first();
        $newest = fn () => Cdr::query()->where('id', '>', $before)
            ->when($customer, fn ($q) => $q->where('customer_account_id', $this->f['customer']->id),
                fn ($q) => $q->whereNull('customer_account_id')->where('callee', $number))
            ->latest('id')->first();
        $deadline = microtime(true) + 15;
        while (! ($cdr = $byCallId()) && microtime(true) < $deadline) {
            if (microtime(true) > $deadline - 10 && ($cdr = $newest())) {
                break;
            }
            usleep(250_000);
        }
        $this->check($cdr !== null, 'no CDR was stored for the call');

        return $cdr;
    }

    private function check(bool $condition, string $message): void
    {
        if (! $condition) {
            throw new RuntimeException($message);
        }
    }

    /** Enable exactly these trunks' routes and reset the customer's credit. */
    private function routes(array $enabled): void
    {
        foreach ($this->f['routes'] as $name => $route) {
            // (string): PHP turns the array key '503' into the integer 503.
            $route->update(['enabled' => in_array((string) $name, $enabled, true)]);
        }
        $this->f['customer']->update(['credit_limit' => '100']);
        DB::table('active_calls')->where('account_id', $this->f['customer']->id)->delete();
    }

    private function waitForGateways(EventSocket $esl): void
    {
        $deadline = microtime(true) + 15;
        foreach (array_keys($this->f['trunks']) as $name) {
            while (str_contains($esl->api("sofia status gateway selftest-{$name}"), 'Invalid Gateway')) {
                if (microtime(true) > $deadline) {
                    throw new RuntimeException("gateway selftest-{$name} did not load into FreeSWITCH");
                }
                usleep(500_000);
            }
        }
    }

    private function waitForPbxUsers(EventSocket $esl): void
    {
        $domain = trim($esl->api('global_getvar domain'));
        $deadline = microtime(true) + 15;
        foreach ([...array_values($this->f['extensions']), $this->f['endpoints']['trunk']] as $ext) {
            while (trim($esl->api("user_exists id {$ext->sip_username} {$domain}")) !== 'true') {
                if (microtime(true) > $deadline) {
                    throw new RuntimeException("SIP user {$ext->sip_username} did not load into FreeSWITCH");
                }
                usleep(500_000);
            }
        }
    }

    private function wsHost(): string
    {
        return (string) (config('softswitch.hostname') ?: parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost');
    }

    private function fixtures(string $ip): void
    {
        // Without model events: this command syncs FreeSWITCH itself, and queued
        // sync jobs would reload gateways in the middle of the test calls.
        Model::withoutEvents(fn () => $this->createFixtures($ip));
    }

    private function createFixtures(string $ip): void
    {
        $deck = function (string $name, string $rate, string $kind = 'carrier'): RateDeck {
            $deck = RateDeck::create(['name' => "SELFTEST {$name}", 'kind' => $kind, 'currency' => 'USD']);
            Rate::create(['rate_deck_id' => $deck->id, 'prefix' => '990', 'rate' => $rate, 'connect_fee' => 0,
                'initial_increment' => 6, 'increment' => 6, 'effective_from' => now()->subDay()]);

            return $deck;
        };

        $plan = RoutingPlan::create(['name' => 'SELFTEST plan', 'mode' => 'lcr', 'max_attempts' => 3]);
        $customer = Account::create([
            'name' => 'Self-test customer', 'code' => self::CUSTOMER, 'is_customer' => true, 'status' => 'active',
            'currency' => 'USD', 'billing_type' => 'postpaid', 'credit_limit' => '100', 'timezone' => 'UTC',
            'sell_rate_deck_id' => $deck('sell', '0.06', 'tariff')->id, 'routing_plan_id' => $plan->id,
        ]);
        AccountIp::create(['account_id' => $customer->id, 'ip' => $ip, 'tech_prefix' => self::TECH, 'description' => 'selftest']);
        $vendor = Account::create([
            'name' => 'Self-test carrier', 'code' => self::VENDOR, 'is_vendor' => true, 'status' => 'active',
            'currency' => 'USD', 'billing_type' => 'postpaid', 'credit_limit' => 0, 'timezone' => 'UTC',
        ]);

        // name => [buy rate, tech prefix that tells the fake carrier what to do]
        $behaviours = ['503' => ['0.010', '8503'], '403' => ['0.012', '8403'], 'busy' => ['0.015', '8486'], 'ok' => ['0.020', '8200']];
        $trunks = $routes = [];
        foreach ($behaviours as $name => [$rate, $prefix]) {
            $trunk = Trunk::create(['account_id' => $vendor->id, 'name' => "selftest {$name}", 'rate_deck_id' => $deck("buy {$name}", $rate)->id,
                'enabled' => true, 'tech_prefix' => $prefix, 'strip_digits' => 0]);
            Gateway::create(['trunk_id' => $trunk->id, 'name' => "selftest-{$name}", 'host' => $ip,
                'port' => (int) config('softswitch.selftest_port'), 'transport' => 'udp', 'register' => false, 'enabled' => true,
                'priority' => 1, 'weight' => 100]);
            $trunks[$name] = $trunk;
            $routes[$name] = RoutingPlanRoute::create(['routing_plan_id' => $plan->id, 'prefix' => '990', 'trunk_id' => $trunk->id,
                'priority' => 1, 'weight' => 100, 'enabled' => false]);
        }

        // PBX: 1001 places calls, 1002 never registers (voicemail), IVR 5000 behind a DID.
        $extensions = [];
        foreach (['1001', '1002'] as $n) {
            $extensions[$n] = PbxExtension::create([
                'account_id' => $customer->id, 'extension' => $n, 'name' => "Selftest {$n}", 'sip_username' => "selftest-{$n}",
                'sip_password' => PbxExtension::generatePassword(), 'caller_id_number' => '15550001000', 'outbound_enabled' => true,
                'voicemail_enabled' => true, 'voicemail_pin' => '246810', 'ring_seconds' => 5, 'enabled' => true,
            ]);
        }
        PbxIvr::create(['account_id' => $customer->id, 'extension' => '5000', 'name' => 'Selftest IVR', 'timeout_seconds' => 2,
            'options' => (object) ['9' => ['type' => 'hangup'], '1' => ['type' => 'voicemail', 'target' => '1002']]]);
        PbxDid::create(['account_id' => $customer->id, 'provider_account_id' => $vendor->id, 'number' => self::DID, 'destination' => ['type' => 'number', 'target' => '5000']]);
        PbxDid::create(['account_id' => $customer->id, 'provider_account_id' => $vendor->id, 'number' => self::BANNED_DID, 'destination' => ['type' => 'number', 'target' => '5000'],
            'status' => 'banned', 'status_reason' => 'Self-test: unpaid']);
        PbxDid::create(['account_id' => null, 'provider_account_id' => $vendor->id, 'number' => self::FREE_DID, 'destination' => null, 'status' => 'free']);

        // PBX/Devices on the fake carrier. Inbound only: calls from this IP must
        // keep being identified by the customer's tech prefix.
        $device = fn (string $name, array $over) => Endpoint::create([
            'account_id' => $customer->id, 'kind' => 'device', 'name' => "Selftest {$name}", 'enabled' => true,
            'hosts' => [$ip], 'transport' => 'udp', 'port' => (int) config('softswitch.selftest_port'),
            'codecs' => ['PCMU', 'PCMA'], 'forward_caller_id' => 'original', ...$over,
        ]);
        $endpoints = [
            'device' => $device('device', ['delivery' => 'sip']),
            'busy' => $device('busy', ['delivery' => 'flow', 'flow' => 'busy', 'forward_number' => self::DEST]),
            // A tenant behind the shared PBX below, recognised by caller number or From domain.
            'office' => $device('office', ['mode' => 'receiving', 'delivery' => 'sip', 'hosts' => [], 'add_one' => true]),
            // An outside PBX on a SIP trunk login.
            'trunk' => $device('trunk', ['delivery' => 'sip', 'hosts' => [], 'sip_username' => 'selftest-trunk', 'sip_password' => Endpoint::generatePassword()]),
        ];
        // Never registers, so calls to it can't connect: they fail over to the device above.
        $endpoints['unreachable'] = $device('unreachable', ['delivery' => 'sip', 'hosts' => [], 'sip_username' => 'selftest-unreachable',
            'sip_password' => Endpoint::generatePassword(), 'failover_endpoint_id' => $endpoints['device']->id]);
        $endpoints['office']->rules()->create(['type' => 'number', 'value' => self::TENANT_NUMBER]);
        $endpoints['office']->rules()->create(['type' => 'domain', 'value' => self::TENANT_DOMAIN]);
        // The shared PBX: this switch's own IP stands in for it (a trusted source).
        $endpoints['pbx'] = Endpoint::create(['kind' => 'pbx', 'name' => 'Selftest shared PBX', 'enabled' => true, 'hosts' => [$ip],
            'transport' => 'udp', 'port' => (int) config('softswitch.selftest_port'), 'codecs' => ['PCMU']]);
        PbxDid::create(['account_id' => $customer->id, 'number' => self::DEVICE_DID, 'destination' => ['type' => 'endpoint', 'target' => (string) $endpoints['device']->id]]);
        PbxDid::create(['account_id' => $customer->id, 'number' => self::FAILOVER_DID, 'destination' => ['type' => 'endpoint', 'target' => (string) $endpoints['unreachable']->id]]);
        PbxDid::create(['account_id' => $customer->id, 'number' => self::NANP_DID, 'destination' => ['type' => 'endpoint', 'target' => (string) $endpoints['device']->id]]);
        PbxDid::create(['account_id' => $customer->id, 'number' => self::BUSY_DEVICE_DID, 'destination' => ['type' => 'endpoint', 'target' => (string) $endpoints['busy']->id]]);

        $this->f = compact('customer', 'vendor', 'trunks', 'routes', 'plan', 'extensions', 'endpoints');
    }

    private function cleanup(): void
    {
        Model::withoutEvents(fn () => DB::transaction(function () {
            $ids = Account::query()->whereIn('code', [self::CUSTOMER, self::VENDOR])->pluck('id');
            DB::table('active_calls')->whereIn('account_id', $ids)->delete();
            $uuids = Cdr::query()->whereIn('customer_account_id', $ids)->pluck('uuid');
            DB::table('cdr_leg_timings')->whereIn('parent_uuid', $uuids)->delete();
            Cdr::query()->whereIn('customer_account_id', $ids)->orWhereIn('vendor_account_id', $ids)->delete();
            // The "unknown customer" scenario's CDRs have no account: they are the
            // test number, sent from the switch's own IP (no real carrier can be).
            if ($ip = config('softswitch.public_ip')) {
                Cdr::query()->whereNull('customer_account_id')->where('callee', self::DEST)
                    ->where('source_ip', $ip)->delete();
            }
            PbxDid::query()->whereNull('account_id')->where('number', self::FREE_DID)->delete();
            Trunk::query()->whereIn('account_id', $ids)->get()->each->delete();
            Account::query()->whereIn('id', $ids)->get()->each->delete();
            RoutingPlan::query()->where('name', 'SELFTEST plan')->delete();
            RateDeck::query()->where('name', 'like', 'SELFTEST %')->delete();
            Endpoint::query()->whereNull('account_id')->where('name', 'like', 'Selftest %')->delete(); // the shared PBX
        }));
    }
}
