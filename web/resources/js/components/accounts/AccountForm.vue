<script setup lang="ts">
import type { Method } from '@inertiajs/core';
import { Form, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import type { DialCountry, DialingScope } from '@/components/accounts/DialingRules.vue';
import DialingRules from '@/components/accounts/DialingRules.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useBilling } from '@/composables/useBilling';
import { titleCase } from '@/lib/format';

export type AccountFormOptions = {
    statuses: string[];
    billingTypes: string[];
    rateDecks: { id: number; name: string; currency: string }[];
    routingPlans: { id: number; name: string }[];
    timezones: string[];
    currencies: { code: string; name: string; top: boolean }[];
    carrierRates: { id: number; name: string; currency: string }[];
    codecs: Record<string, string>;
    countries: DialCountry[];
    billingProfiles: { id: number; name: string }[];
    taxRegions: { country: string; regions: { code: string; name: string }[] }[];
    /** Settings → STIR/SHAKEN while it's on (null: off, the fields are hidden). */
    stir: { signing: boolean; verifying: boolean } | null;
};

export type AccountFormValues = {
    name: string;
    code: string;
    is_customer: boolean;
    is_vendor: boolean;
    status: string;
    currency: string;
    billing_type: string;
    credit_limit: string;
    low_balance_threshold: string | null;
    timezone: string;
    billing_email: string | null;
    noc_email: string | null;
    sell_rate_deck_id: number | null;
    routing_plan_id: number | null;
    max_channels: number | null;
    burst_channels: number;
    max_cps: string | null;
    notes: string | null;
    billing_profile_id: number | null;
    tax_region: string | null;
    dialing_scope: DialingScope;
    dialing_countries: string[];
    intl_max_calls_hour: number | null;
    intl_max_spend_hour: string | null;
    stir_attest: 'A' | 'B' | 'C' | null;
    stir_verify: 'off' | 'record' | 'reject';
    // Carriers
    carrier_rate_deck_id: number | null;
    max_inbound: number | null;
    max_outbound: number | null;
    max_total: number | null;
    divert_at_pct: number;
    resume_below_pct: number;
    outbound_cps: string | null;
    codecs: string[];
    tech_prefix: string;
    strip_digits: number;
};

const props = defineProps<{
    action: { action: string; method: Method };
    options: AccountFormOptions;
    account?: Partial<AccountFormValues>;
    submitLabel: string;
    cancelHref: string;
    /** Set by the page: Billing → Accounts makes customers, Routing → Carriers makes carriers. */
    role: 'customer' | 'carrier';
}>();

const v: Partial<AccountFormValues> = {
    status: 'active',
    currency: 'CAD',
    billing_type: 'prepaid',
    credit_limit: '0',
    timezone: 'UTC',
    is_customer: true,
    ...props.account,
};

const select = 'form-select';
const topCurrencies = props.options.currencies.filter((c) => c.top);
const otherCurrencies = props.options.currencies.filter((c) => !c.top);

// Settings → Billing off: balances aren't used, so the billing fields are kept as they are (hidden).
const billing = useBilling();
// Balance, credit and alerts are customer billing; carriers are paid through carrier payables.
const customerBilling = computed(() => billing.value && props.role === 'customer');
// A new customer can start on a billing profile; afterwards it's changed on the customer's page.
const isNew = !props.account || !('id' in props.account);
</script>

<template>
    <Form v-bind="action" class="ss-stack-4" v-slot="{ errors, processing }">
        <section class="ss-grid gap-4 ss-cols-sm-2">
            <div class="ss-grid gap-2 ss-span-sm-2">
                <Label for="name">Company name</Label>
                <Input id="name" name="name" :default-value="v.name" required />
                <InputError :message="errors.name" />
            </div>

            <div class="ss-grid gap-2">
                <Label for="code">Account code</Label>
                <Input id="code" name="code" :default-value="v.code" required maxlength="32" placeholder="ACME01" class="text-uppercase" />
                <p class="small text-secondary">Short reference used on CDRs and invoices.</p>
                <InputError :message="errors.code" />
            </div>

            <div class="ss-grid gap-2">
                <Label for="status">Status</Label>
                <select id="status" name="status" :class="select">
                    <option v-for="s in options.statuses" :key="s" :value="s" :selected="s === v.status">{{ titleCase(s) }}</option>
                </select>
                <InputError :message="errors.status" />
            </div>

            <input type="hidden" name="role" :value="role" />
            <InputError :message="errors.is_customer" class="ss-span-sm-2" />
        </section>

        <section class="ss-grid gap-4 ss-cols-sm-2">
            <h2 class="fw-semibold ss-span-sm-2">{{ customerBilling ? 'Billing' : 'Currency and contacts' }}</h2>

            <template v-if="!customerBilling">
                <input type="hidden" name="billing_type" :value="v.billing_type" />
                <input type="hidden" name="credit_limit" :value="v.credit_limit" />
                <input type="hidden" name="low_balance_threshold" :value="v.low_balance_threshold ?? ''" />
                <input type="hidden" name="tax_region" :value="v.tax_region ?? ''" />
            </template>
            <input v-if="!billing" type="hidden" name="billing_email" :value="v.billing_email ?? ''" />

            <div v-if="customerBilling" class="ss-grid gap-2">
                <Label for="billing_type">Billing type</Label>
                <select id="billing_type" name="billing_type" :class="select">
                    <option v-for="b in options.billingTypes" :key="b" :value="b" :selected="b === v.billing_type">{{ titleCase(b) }}</option>
                </select>
                <InputError :message="errors.billing_type" />
            </div>

            <div v-if="customerBilling" class="ss-grid gap-2">
                <Label for="credit_limit">Credit limit</Label>
                <Input id="credit_limit" name="credit_limit" type="number" step="0.01" min="0" :default-value="v.credit_limit" required />
                <p class="small text-secondary">How far below zero the balance may go before calls are refused.</p>
                <InputError :message="errors.credit_limit" />
            </div>

            <div v-if="customerBilling" class="ss-grid gap-2">
                <Label for="low_balance_threshold">Low-balance alert below</Label>
                <Input id="low_balance_threshold" name="low_balance_threshold" type="number" step="0.01" min="0" :default-value="v.low_balance_threshold ?? ''" placeholder="No alerts" />
                <p class="small text-secondary">Emails the customer (and you) once when funds available for calls drop below this.</p>
                <InputError :message="errors.low_balance_threshold" />
            </div>

            <div v-if="customerBilling && isNew" class="ss-grid gap-2">
                <Label for="billing_profile_id">Billing profile</Label>
                <select id="billing_profile_id" name="billing_profile_id" :class="select">
                    <option value="">— None (pay per minute) —</option>
                    <option v-for="p in options.billingProfiles" :key="p.id" :value="p.id" :selected="p.id === v.billing_profile_id">{{ p.name }}</option>
                </select>
                <p class="small text-secondary">Its items go on the customer's bill from today (prorated). Change it later on the customer's page.</p>
                <InputError :message="errors.billing_profile_id" />
            </div>

            <div v-if="customerBilling" class="ss-grid gap-2">
                <Label for="tax_region">Tax region</Label>
                <select id="tax_region" name="tax_region" :class="select">
                    <option value="">— None (no tax) —</option>
                    <optgroup v-for="g in options.taxRegions" :key="g.country" :label="g.country">
                        <option v-for="r in g.regions" :key="r.code" :value="r.code" :selected="r.code === v.tax_region">{{ r.name }}</option>
                    </optgroup>
                </select>
                <p class="small text-secondary mb-0">Where the customer is taxed (Billing → Taxes). Plan items and calls are taxed at that region's rates.</p>
                <InputError :message="errors.tax_region" />
            </div>

            <div class="ss-grid gap-2">
                <Label for="currency">Currency</Label>
                <select id="currency" name="currency" :class="select" required>
                    <option v-for="c in topCurrencies" :key="c.code" :value="c.code" :selected="c.code === v.currency">{{ c.code }} — {{ c.name }}</option>
                    <option disabled>──────────</option>
                    <option v-for="c in otherCurrencies" :key="c.code" :value="c.code" :selected="c.code === v.currency">{{ c.code }} — {{ c.name }}</option>
                </select>
                <InputError :message="errors.currency" />
            </div>

            <div class="ss-grid gap-2">
                <Label for="timezone">{{ customerBilling ? 'Billing time zone' : 'Time zone' }}</Label>
                <select id="timezone" name="timezone" :class="select">
                    <option v-for="tz in options.timezones" :key="tz" :value="tz" :selected="tz === v.timezone">{{ tz }}</option>
                </select>
                <InputError :message="errors.timezone" />
            </div>

            <div v-if="billing" class="ss-grid gap-2">
                <Label for="billing_email">Billing email</Label>
                <Input id="billing_email" name="billing_email" type="email" :default-value="v.billing_email ?? ''" />
                <InputError :message="errors.billing_email" />
            </div>

            <div class="ss-grid gap-2">
                <Label for="noc_email">NOC email</Label>
                <Input id="noc_email" name="noc_email" type="email" :default-value="v.noc_email ?? ''" />
                <InputError :message="errors.noc_email" />
            </div>
        </section>

        <section v-if="role === 'customer'" class="ss-grid gap-4 ss-cols-sm-2">
            <div class="ss-span-sm-2">
                <h2 class="fw-semibold">Customer settings</h2>
                <p class="small text-secondary">Used when this account sends us traffic.</p>
            </div>

            <div class="ss-grid gap-2">
                <Label for="sell_rate_deck_id">Tariffs</Label>
                <select id="sell_rate_deck_id" name="sell_rate_deck_id" :class="select">
                    <option value="">— None —</option>
                    <option v-for="d in options.rateDecks" :key="d.id" :value="d.id" :selected="d.id === v.sell_rate_deck_id">{{ d.name }} ({{ d.currency }})</option>
                </select>
                <InputError :message="errors.sell_rate_deck_id" />
            </div>

            <div class="ss-grid gap-2">
                <Label for="routing_plan_id">LCR group</Label>
                <select id="routing_plan_id" name="routing_plan_id" :class="select">
                    <option value="">— None —</option>
                    <option v-for="p in options.routingPlans" :key="p.id" :value="p.id" :selected="p.id === v.routing_plan_id">{{ p.name }}</option>
                </select>
                <InputError :message="errors.routing_plan_id" />
            </div>

            <div class="ss-grid gap-2">
                <Label for="max_channels">Max concurrent calls</Label>
                <Input id="max_channels" name="max_channels" type="number" min="1" :default-value="v.max_channels ?? ''" placeholder="Unlimited" />
                <p class="small text-secondary mb-0">Calls in (on their DIDs) and out, counted together.</p>
                <InputError :message="errors.max_channels" />
            </div>

            <div class="ss-grid gap-2">
                <Label for="burst_channels">Burstable lines</Label>
                <Input id="burst_channels" name="burst_channels" type="number" min="0" :default-value="v.burst_channels ?? 0" />
                <p class="small text-secondary mb-0">Extra calls on top of Max concurrent calls when they get busy. 0 means none, not unlimited.</p>
                <InputError :message="errors.burst_channels" />
            </div>

            <div class="ss-grid gap-2">
                <Label for="max_cps">Max calls per second</Label>
                <Input id="max_cps" name="max_cps" type="number" step="0.1" min="0.1" :default-value="v.max_cps ?? ''" placeholder="Unlimited" />
                <InputError :message="errors.max_cps" />
            </div>

            <DialingRules :countries="options.countries" :scope="v.dialing_scope" :selected="v.dialing_countries" :errors="errors" />

            <div class="ss-span-sm-2">
                <h3 class="fw-semibold mb-1">International fraud cap</h3>
                <p class="small text-secondary mb-0">
                    Limits calls outside Canada and the USA in any hour; more are refused (403) and a fraud alert opens.
                    A call is cut off when it alone would reach the spend limit. Leave empty for no limit.
                </p>
            </div>

            <div class="ss-grid gap-2">
                <Label for="intl_max_calls_hour">International calls per hour</Label>
                <Input id="intl_max_calls_hour" name="intl_max_calls_hour" type="number" min="0" :default-value="v.intl_max_calls_hour ?? ''" placeholder="No limit" />
                <InputError :message="errors.intl_max_calls_hour" />
            </div>

            <div class="ss-grid gap-2">
                <Label for="intl_max_spend_hour">International spend per hour</Label>
                <Input id="intl_max_spend_hour" name="intl_max_spend_hour" type="number" step="0.01" min="0" :default-value="v.intl_max_spend_hour ?? ''" placeholder="No limit" />
                <p class="small text-secondary mb-0">In the account's currency, at its tariff's prices.</p>
                <InputError :message="errors.intl_max_spend_hour" />
            </div>

            <template v-if="options.stir">
                <div class="ss-grid gap-2">
                    <Label for="stir_attest">STIR/SHAKEN signing</Label>
                    <select id="stir_attest" name="stir_attest" :class="select">
                        <option value="" :selected="!v.stir_attest">Don't sign</option>
                        <option value="A" :selected="v.stir_attest === 'A'">A: full (we know the customer and they may use the number)</option>
                        <option value="B" :selected="v.stir_attest === 'B'">B: partial (we know the customer, not the number)</option>
                        <option value="C" :selected="v.stir_attest === 'C'">C: gateway (we only know where the call came from)</option>
                    </select>
                    <p class="small text-secondary mb-0">
                        Signs their calls to carriers with your certificate. Calls they send already signed are passed on unchanged.
                        <span v-if="!options.stir.signing" class="text-warning">No certificate is set up yet (Settings → STIR/SHAKEN).</span>
                    </p>
                    <InputError :message="errors.stir_attest" />
                </div>

                <div class="ss-grid gap-2">
                    <Label for="stir_verify">STIR/SHAKEN verification</Label>
                    <select id="stir_verify" name="stir_verify" :class="select">
                        <option value="off" :selected="(v.stir_verify ?? 'off') === 'off'">Off</option>
                        <option value="record" :selected="v.stir_verify === 'record'">Check and record the result</option>
                        <option value="reject" :selected="v.stir_verify === 'reject'">Check, and refuse bad signatures (438)</option>
                    </select>
                    <p class="small text-secondary mb-0">
                        Checks the Identity header on calls they send; the result is shown on the call record. Unsigned calls are let through.
                        <span v-if="!options.stir.verifying" class="text-warning">No trusted roots are set up yet (Settings → STIR/SHAKEN).</span>
                    </p>
                    <InputError :message="errors.stir_verify" />
                </div>
            </template>
        </section>

        <section v-if="role === 'carrier'" class="ss-grid gap-4 ss-cols-sm-2">
            <div class="ss-span-sm-2">
                <h2 class="fw-semibold">Carrier settings</h2>
                <p class="small text-secondary">Its SIP trunks (IP/FQDN, port, transport) are added on the carrier's page after saving.</p>
            </div>

            <div class="ss-grid gap-2">
                <Label for="max_inbound">Max concurrent calls inbound</Label>
                <Input id="max_inbound" name="max_inbound" type="number" min="1" :default-value="v.max_inbound ?? ''" placeholder="Unlimited" />
                <p class="small text-secondary">Calls this carrier sends us at once (its DIDs). More are refused with 503.</p>
                <InputError :message="errors.max_inbound" />
            </div>

            <div class="ss-grid gap-2">
                <Label for="max_outbound">Max concurrent calls outbound</Label>
                <Input id="max_outbound" name="max_outbound" type="number" min="1" :default-value="v.max_outbound ?? ''" placeholder="Unlimited" />
                <p class="small text-secondary">Calls we send it at once. When full, calls go to the next carrier in the LCR group.</p>
                <InputError :message="errors.max_outbound" />
            </div>

            <div class="ss-grid gap-2">
                <Label for="max_total">Max concurrent calls bi-directional</Label>
                <Input id="max_total" name="max_total" type="number" min="1" :default-value="v.max_total ?? ''" placeholder="Unlimited" />
                <p class="small text-secondary">
                    For a two-way trunk: calls in and out counted together, e.g. 100 shared as 60 in + 40 out. The limits in and out above still
                    apply on their own; leave them empty to let either side use all the lines.
                </p>
                <InputError :message="errors.max_total" />
            </div>

            <div class="ss-grid gap-2">
                <Label for="divert_at_pct">Divert calls out at (%)</Label>
                <Input id="divert_at_pct" name="divert_at_pct" type="number" min="1" max="100" :default-value="v.divert_at_pct ?? 85" />
                <p class="small text-secondary">
                    When this share of the bi-directional lines is in use (85%: 85 of 100), new calls out go to the routing plan's other carriers,
                    even at a loss, so callers on this carrier's DIDs don't get busy. An alert is emailed (Alerts → Carrier lines full).
                </p>
                <InputError :message="errors.divert_at_pct" />
            </div>

            <div class="ss-grid gap-2">
                <Label for="resume_below_pct">Back to normal under (%)</Label>
                <Input id="resume_below_pct" name="resume_below_pct" type="number" min="0" max="100" :default-value="v.resume_below_pct ?? 50" />
                <p class="small text-secondary">Calls out keep going to other carriers until fewer than this share of the lines are in use (50%: under 50 of 100).</p>
                <InputError :message="errors.resume_below_pct" />
            </div>

            <div class="ss-grid gap-2 ss-span-sm-2">
                <span class="form-label mb-0">Codecs</span>
                <div class="d-flex flex-wrap gap-3">
                    <label v-for="(label, c) in options.codecs" :key="c" class="d-flex align-items-center gap-2">
                        <input type="checkbox" name="codecs[]" :value="c" :checked="(v.codecs ?? ['PCMU', 'PCMA']).includes(c)" class="form-check-input m-0" />
                        {{ label }}
                    </label>
                </div>
                <p class="small text-secondary">Offered on every call we send this carrier, in this order (G.711 µ-law first); the switch transcodes when the caller uses another codec.</p>
                <InputError :message="errors.codecs" />
            </div>

            <div class="ss-grid gap-2">
                <Label for="carrier_rate_deck_id">Carrier rates</Label>
                <select id="carrier_rate_deck_id" name="carrier_rate_deck_id" :class="select">
                    <option value="">— None —</option>
                    <option v-for="d in options.carrierRates" :key="d.id" :value="d.id" :selected="d.id === v.carrier_rate_deck_id">{{ d.name }} ({{ d.currency }})</option>
                </select>
                <p class="small text-secondary">What this carrier charges us. Calls are only routed to it for destinations with a rate.</p>
                <InputError :message="errors.carrier_rate_deck_id" />
            </div>

            <div class="ss-grid gap-2">
                <Label for="outbound_cps">Max calls per second outbound</Label>
                <Input id="outbound_cps" name="outbound_cps" type="number" step="0.1" min="0.1" :default-value="v.outbound_cps ?? ''" placeholder="Unlimited" />
                <InputError :message="errors.outbound_cps" />
            </div>

            <div class="ss-grid gap-2">
                <Label for="strip_digits">Strip leading digits</Label>
                <Input id="strip_digits" name="strip_digits" type="number" min="0" max="15" :default-value="v.strip_digits ?? 0" />
                <InputError :message="errors.strip_digits" />
            </div>

            <div class="ss-grid gap-2">
                <Label for="tech_prefix">Tech prefix</Label>
                <Input id="tech_prefix" name="tech_prefix" :default-value="v.tech_prefix ?? ''" placeholder="None" class="font-monospace" />
                <p class="small text-secondary">Added in front of the number sent to this carrier, after stripping.</p>
                <InputError :message="errors.tech_prefix" />
            </div>
        </section>

        <div class="ss-grid gap-2">
            <Label for="notes">Notes</Label>
            <textarea
                id="notes"
                name="notes"
                rows="3"
                class="form-control"
                >{{ v.notes ?? '' }}</textarea
            >
            <InputError :message="errors.notes" />
        </div>

        <div class="d-flex align-items-center gap-2">
            <Button :disabled="processing">{{ submitLabel }}</Button>
            <Button variant="ghost" as-child><Link :href="cancelHref">Cancel</Link></Button>
        </div>
    </Form>
</template>
