<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Download } from '@lucide/vue';
import { computed, reactive } from 'vue';
import Heading from '@/components/Heading.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { dateTime, fromZonedInput, timeZone, toZonedInput } from '@/lib/format';
import { selectClass } from '@/lib/ui';
import { download as exportCsv, index, pcap, show } from '@/routes/cdrs';

type Flow = 'incoming' | 'incoming_forwarded' | 'outgoing' | 'internal';

type Row = {
    id: number;
    started_at: string;
    caller: string | null;
    callee: string;
    destination: string | null;
    billsec: number;
    sip_code: number | null;
    hangup_cause: string | null;
    attempts: number;
    sell_cost: string | null;
    buy_cost: string | null;
    margin: string | null;
    has_pcap: boolean;
    pcap_pending: boolean;
    answered: boolean;
    flow: Flow;
    did: string | null;
    customer: string | null;
    vendor: string | null;
    trunk: string | null;
};

const props = defineProps<{
    cdrs: { data: Row[]; prev_page_url: string | null; next_page_url: string | null; from: number | null; to: number | null };
    summary: { calls: number; answered: number; rejected: number; busy: number; missed: number; failed: number; asr: number | null; acd: number | null; minutes: number; sell: string; buy: string; margin: string };
    filters: Record<string, string | number>;
    currency: string;
    options: {
        customers: { id: number; code: string; name: string }[];
        vendors: { id: number; code: string; name: string }[];
        trunks: { id: number; label: string }[];
    };
}>();

defineOptions({ layout: { breadcrumbs: [{ title: 'Call records', href: index() }] } });


const f = reactive({
    from: toZonedInput(props.filters.from),
    to: toZonedInput(props.filters.to),
    customer: String(props.filters.customer ?? ''),
    vendor: String(props.filters.vendor ?? ''),
    trunk: String(props.filters.trunk ?? ''),
    status: String(props.filters.status ?? ''),
    direction: String(props.filters.direction ?? ''),
    number: String(props.filters.number ?? ''),
    caller: String(props.filters.caller ?? ''),
    sip: String(props.filters.sip ?? ''),
});

const query = computed(() => {
    const q: Record<string, string> = {};
    for (const [k, v] of Object.entries(f)) {
        if (v === '') continue;
        q[k] = k === 'from' || k === 'to' ? fromZonedInput(v) : v;
    }
    return q;
});

function apply() {
    router.get(index.url({ query: query.value }), {}, { preserveState: true, replace: true });
}

function preset(hours: number) {
    const now = new Date();
    f.to = toZonedInput(now.toISOString());
    f.from = toZonedInput(new Date(now.getTime() - hours * 3600_000).toISOString());
    apply();
}

// Busy (486, 600 or USER_BUSY) is its own outcome, not a failure (App\Models\Cdr::BUSY_SQL).
const busy = (r: Row) => !r.answered && (r.sip_code === 486 || r.sip_code === 600 || r.hangup_cause === 'USER_BUSY');
// Missed (487 or ORIGINATOR_CANCEL): the caller hung up before it was answered (Cdr::MISSED_SQL).
const missed = (r: Row) => !r.answered && !busy(r) && (r.sip_code === 487 || r.hangup_cause === 'ORIGINATOR_CANCEL');
const outcome = (r: Row) => (r.answered ? 'answered' : busy(r) ? 'busy' : missed(r) ? 'missed' : r.attempts === 0 ? 'rejected' : 'failed');
const variant = (r: Row) => (r.answered ? 'success' : busy(r) ? 'orange' : missed(r) ? 'purple' : r.attempts === 0 ? 'destructive' : 'secondary');
const flows: Record<Flow, { label: string; variant: 'default' | 'secondary' | 'outline' }> = {
    incoming: { label: 'Incoming', variant: 'default' },
    incoming_forwarded: { label: 'Incoming (forwarded)', variant: 'default' },
    outgoing: { label: 'Outgoing', variant: 'outline' },
    internal: { label: 'Internal', variant: 'secondary' },
};
const duration = (s: number) => (s >= 60 ? `${Math.floor(s / 60)}m ${s % 60}s` : `${s}s`);
</script>

<template>
    <Head title="Call records" />

    <div class="ss-stack-4">
        <div class="d-flex flex-wrap align-items-start justify-content-between gap-3">
            <Heading title="Call records" description="Every call, with where it went and what it earned" />
            <Button variant="outline" as-child>
                <a :href="exportCsv.url({ query })"><Download class="icon" /> Export CSV</a>
            </Button>
        </div>

        <form class="ss-grid gap-2 rounded border p-3 ss-cols-sm-2 ss-cols-lg-4" @submit.prevent="apply">
            <div class="ss-grid gap-1">
                <Label for="from">From ({{ timeZone }})</Label>
                <Input id="from" v-model="f.from" type="datetime-local" />
            </div>
            <div class="ss-grid gap-1">
                <Label for="to">To ({{ timeZone }})</Label>
                <Input id="to" v-model="f.to" type="datetime-local" />
            </div>
            <div class="ss-grid gap-1">
                <Label for="customer">Customer</Label>
                <select id="customer" v-model="f.customer" :class="selectClass">
                    <option value="">Any</option>
                    <option v-for="c in options.customers" :key="c.id" :value="String(c.id)">{{ c.code }} — {{ c.name }}</option>
                </select>
            </div>
            <div class="ss-grid gap-1">
                <Label for="vendor">Carrier</Label>
                <select id="vendor" v-model="f.vendor" :class="selectClass">
                    <option value="">Any</option>
                    <option v-for="v in options.vendors" :key="v.id" :value="String(v.id)">{{ v.code }} — {{ v.name }}</option>
                </select>
            </div>
            <div class="ss-grid gap-1">
                <Label for="trunk">Trunk</Label>
                <select id="trunk" v-model="f.trunk" :class="selectClass">
                    <option value="">Any</option>
                    <option v-for="t in options.trunks" :key="t.id" :value="String(t.id)">{{ t.label }}</option>
                </select>
            </div>
            <div class="ss-grid gap-1">
                <Label for="direction">Direction</Label>
                <select id="direction" v-model="f.direction" :class="selectClass">
                    <option value="">Any</option>
                    <option value="incoming">Incoming (DIDs)</option>
                    <option value="outgoing">Outgoing</option>
                    <option value="internal">Internal (PBX)</option>
                </select>
            </div>
            <div class="ss-grid gap-1">
                <Label for="status">Outcome</Label>
                <select id="status" v-model="f.status" :class="selectClass">
                    <option value="">Any</option>
                    <option value="answered">Answered</option>
                    <option value="busy">Busy</option>
                    <option value="missed">Missed (caller hung up first)</option>
                    <option value="failed">Failed (carriers tried, not busy or missed)</option>
                    <option value="rejected">Rejected (not routed)</option>
                </select>
            </div>
            <div class="ss-grid gap-1">
                <Label for="number">Number / prefix</Label>
                <Input id="number" v-model="f.number" placeholder="e.g. 4420" class="font-monospace" />
            </div>
            <div class="ss-grid gap-1">
                <Label for="caller">Caller ID</Label>
                <Input id="caller" v-model="f.caller" class="font-monospace" />
            </div>
            <div class="ss-grid gap-1">
                <Label for="sip">SIP code</Label>
                <Input id="sip" v-model="f.sip" type="number" min="100" max="699" placeholder="e.g. 503" />
            </div>
            <div class="d-flex flex-wrap align-items-end gap-2 ss-span-sm-2 ss-span-lg-3">
                <Button>Apply</Button>
                <Button type="button" variant="ghost" @click="preset(1)">Last hour</Button>
                <Button type="button" variant="ghost" @click="preset(24)">24 hours</Button>
                <Button type="button" variant="ghost" @click="preset(24 * 7)">7 days</Button>
            </div>
        </form>

        <div class="ss-grid gap-3 ss-cols-sm-2 ss-cols-lg-4">
            <div class="card card-body p-2">
                <p class="small text-secondary">Calls</p>
                <p class="fs-2 fw-semibold tabular-nums">{{ summary.calls.toLocaleString() }}</p>
                <p class="small text-secondary">{{ summary.rejected.toLocaleString() }} rejected · {{ summary.busy.toLocaleString() }} busy · {{ summary.missed.toLocaleString() }} missed</p>
            </div>
            <div class="card card-body p-2">
                <p class="small text-secondary">ASR</p>
                <p class="fs-2 fw-semibold tabular-nums">{{ summary.asr === null ? '—' : `${summary.asr}%` }}</p>
                <p class="small text-secondary">of routed calls</p>
            </div>
            <div class="card card-body p-2">
                <p class="small text-secondary">ACD</p>
                <p class="fs-2 fw-semibold tabular-nums">{{ summary.acd === null ? '—' : duration(summary.acd) }}</p>
            </div>
            <div class="card card-body p-2">
                <p class="small text-secondary">Minutes</p>
                <p class="fs-2 fw-semibold tabular-nums">{{ summary.minutes.toLocaleString() }}</p>
            </div>
        </div>

        <div class="card table-responsive">
            <table class="table table-vcenter card-table table-tight">
                <thead>
                    <tr>
                        <th>Started</th>
                        <th>Direction</th>
                        <th>Customer</th>
                        <th>From → To</th>
                        <th>Outcome</th>
                        <th>Carrier</th>
                        <th class="text-end">Duration</th>
                        <th class="text-end">PCAP</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="r in cdrs.data" :key="r.id">
                        <td class="text-nowrap">
                            <Link :href="show(r.id)">{{ dateTime(r.started_at) }}</Link>
                        </td>
                        <td class="text-nowrap"><Badge :variant="flows[r.flow].variant">{{ flows[r.flow].label }}</Badge></td>
                        <td>{{ r.customer ?? '—' }}</td>
                        <td class="font-monospace small">
                            {{ r.caller ?? '?' }} → {{ r.flow === 'incoming_forwarded' ? `${r.did} → ${r.destination}` : (r.destination ?? r.callee) }}
                        </td>
                        <td class="text-nowrap">
                            <Badge :variant="variant(r)">{{ outcome(r) }}</Badge>
                            <span class="ms-1 small text-secondary">{{ r.sip_code ?? '' }} {{ r.answered ? '' : r.hangup_cause }}</span>
                        </td>
                        <td class="small">
                            <span v-if="r.vendor">{{ r.vendor }}<template v-if="r.trunk"> / {{ r.trunk }}</template></span>
                            <span v-else class="text-secondary">{{ r.attempts ? `${r.attempts} tried` : '—' }}</span>
                        </td>
                        <td class="text-end tabular-nums">{{ r.answered ? duration(r.billsec) : '—' }}</td>
                        <td class="text-end">
                            <a v-if="r.has_pcap" :href="pcap(r.id).url" title="Download the SIP capture (PCAP)" aria-label="Download PCAP"><Download class="icon" /></a>
                            <span v-else class="text-secondary" :title="r.pcap_pending ? 'Being prepared' : 'No capture for this call'">{{ r.pcap_pending ? '…' : '—' }}</span>
                        </td>
                    </tr>
                    <tr v-if="cdrs.data.length === 0">
                        <td colspan="8" class="text-center text-secondary">No calls in this range.</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div v-if="cdrs.prev_page_url || cdrs.next_page_url" class="d-flex justify-content-between">
            <Link v-if="cdrs.prev_page_url" :href="cdrs.prev_page_url" preserve-scroll class="rounded border px-2 py-1">← Newer</Link>
            <span v-else />
            <Link v-if="cdrs.next_page_url" :href="cdrs.next_page_url" preserve-scroll class="rounded border px-2 py-1">Older →</Link>
        </div>
    </div>
</template>
