<script setup lang="ts">
/**
 * Settings → Logs: search the SIP messages the switch saw (its raw capture:
 * every message on the SIP ports, including ones the firewall drops) or
 * FreeSWITCH's own log, by IP, number, username or Call-ID. A search runs on
 * the server's queue; the page checks for the result. "Keep refreshing"
 * searches again every 10 seconds, to watch a phone or PBX trying to connect.
 */
import { Link, Head, router, useForm, usePoll } from '@inertiajs/vue3';
import { Check, Copy } from '@lucide/vue';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import LogController from '@/actions/App/Http/Controllers/Settings/LogController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { dateTime } from '@/lib/format';
import { selectClass } from '@/lib/ui';
import { edit as capturesSettings } from '@/routes/captures';
import { index } from '@/routes/logs';

type SipMessage = { time: number; from: string; to: string; transport: string; text: string; summary: string; why: string | null };
type Search = {
    token: string;
    state: 'searching' | 'done' | 'failed';
    source: 'sip' | 'freeswitch';
    query: string;
    minutes: number;
    at?: string;
    error?: string;
    messages?: SipMessage[];
    files?: number;
    captures?: boolean;
    lines?: string[];
    readable?: boolean;
};

const props = defineProps<{
    sources: Record<'sip' | 'freeswitch', string>;
    windows: Record<string, string>;
    captures: boolean;
    search: Search | null;
}>();

defineOptions({ layout: { breadcrumbs: [{ title: 'Logs', href: index() }] } });

const form = useForm({
    source: props.search?.source ?? 'sip',
    text: props.search?.query ?? '',
    minutes: props.search?.minutes ?? 15,
});
function run() {
    form.post(LogController.search.url(), { preserveScroll: true, preserveState: true });
}

// While the server searches, check for the result.
const searching = computed(() => props.search?.state === 'searching');
const { start, stop } = usePoll(1500, { only: ['search'] }, { autoStart: false });
watch(searching, (s) => (s ? start() : stop()), { immediate: true });

// Keep refreshing: search again 10 seconds after each result.
const follow = ref(false);
let timer: ReturnType<typeof setTimeout> | undefined;
watch(
    () => [follow.value, props.search?.state, props.search?.at] as const,
    ([on, state]) => {
        clearTimeout(timer);
        if (on && state !== 'searching') timer = setTimeout(run, 10_000);
    },
    { immediate: true },
);
onBeforeUnmount(() => clearTimeout(timer));

// Opened messages, by the message (so they stay open when the order flips).
const open = ref<Set<string>>(new Set());
const id = (m: SipMessage) => `${m.time}|${m.from}|${m.to}|${m.summary}`;
const toggle = (m: SipMessage) => (open.value.has(id(m)) ? open.value.delete(id(m)) : open.value.add(id(m)));
// Copy a message, or everything shown (the lines are plain text, so a part can also be selected by hand).
const copied = ref('');
async function copy(key: string, text: string) {
    try {
        await navigator.clipboard.writeText(text);
        copied.value = key;
        setTimeout(() => (copied.value = ''), 1500);
    } catch {
        // Clipboard blocked: select the text on screen instead.
    }
}
const stamp = (t: number) => new Date(t * 1000).toISOString().replace('T', ' ').replace('Z', ' UTC');
const messageText = (m: SipMessage) => `${stamp(m.time)}  ${m.from} -> ${m.to}  (${m.transport})\n${m.text.trimEnd()}${m.why ? `\n[Why: ${m.why}]` : ''}`;
// Newest at the top by default, for both SIP messages and the FreeSWITCH log.
const newest = ref(true);
const messages = computed(() => (newest.value ? [...(props.search?.messages ?? [])].reverse() : (props.search?.messages ?? [])));
const lines = computed(() => (newest.value ? [...(props.search?.lines ?? [])].reverse() : (props.search?.lines ?? [])));
const order = computed(() => (newest.value ? 'newest first' : 'oldest first'));
const time = (t: number) => new Date(t * 1000).toLocaleTimeString(undefined, { hour12: false }) + `.${String(Math.floor((t % 1) * 1000)).padStart(3, '0')}`;
// Responses by class; requests (REGISTER, INVITE...) in blue.
function variant(summary: string): 'success' | 'destructive' | 'warning' | 'outline' | 'secondary' {
    const code = Number(summary.match(/^SIP\/2\.0 (\d{3})/)?.[1] ?? 0);
    if (!code) return 'outline';
    if (code === 401 || code === 407) return 'warning';
    if (code >= 400) return 'destructive';
    if (code >= 200) return 'success';
    return 'secondary';
}
</script>

<template>
    <Head title="Logs" />

    <h1 class="visually-hidden">Logs</h1>

    <div class="ss-stack-4">
        <Heading
            variant="small"
            title="Logs"
            description="What the switch saw: SIP messages (including ones the firewall dropped) and FreeSWITCH's own log. Search by IP address, phone number, SIP username or Call-ID."
        />

        <div v-if="form.source === 'sip' && !captures" class="alert alert-warning mb-0">
            SIP messages are only recorded while call captures are on. Turn them on in
            <Link :href="capturesSettings()" class="fw-medium">Settings → Call captures</Link>, then try again.
        </div>

        <form class="card card-body ss-grid gap-3 ss-gtc-sm-auto-1fr-2fr-auto align-items-sm-end" @submit.prevent="run">
            <div class="ss-grid gap-1">
                <Label>Show</Label>
                <div class="btn-group" role="group" aria-label="Log">
                    <template v-for="(label, k) in sources" :key="k">
                        <input :id="`source_${k}`" v-model="form.source" type="radio" class="btn-check" :value="k" />
                        <label class="btn btn-outline-primary" :for="`source_${k}`">{{ label }}</label>
                    </template>
                </div>
            </div>
            <div class="ss-grid gap-1">
                <Label for="minutes">From</Label>
                <select id="minutes" v-model.number="form.minutes" :class="selectClass" class="ss-minw-48">
                    <option v-for="(label, m) in windows" :key="m" :value="Number(m)">{{ label }}</option>
                </select>
            </div>
            <div class="ss-grid gap-1">
                <Label for="query">Containing</Label>
                <Input id="query" v-model="form.text" class="font-monospace" maxlength="200" placeholder="IP, number, username or Call-ID (blank: everything)" />
                <InputError :message="form.errors.text" />
            </div>
            <Button type="submit" :disabled="form.processing || searching">Search</Button>
            <div class="d-flex flex-wrap align-items-center column-gap-4 row-gap-2 small ss-span-sm-4">
                <label class="d-flex align-items-center gap-2">
                    <input v-model="follow" type="checkbox" class="form-check-input m-0" /> Keep refreshing (every 10 seconds), e.g. while a phone tries to connect
                </label>
                <label class="d-flex align-items-center gap-2">
                    <input v-model="newest" type="checkbox" class="form-check-input m-0" /> Newest at the top
                </label>
            </div>
        </form>

        <div v-if="searching" class="d-flex align-items-center gap-2 text-secondary"><Spinner /> Searching on the server…</div>
        <div v-else-if="search?.state === 'failed'" class="alert alert-danger mb-0">{{ search.error }}</div>

        <!-- SIP messages -->
        <section v-else-if="search?.state === 'done' && search.source === 'sip'" class="ss-stack-2">
            <div class="small text-secondary">
                {{ search.messages!.length }} message(s){{ search.messages!.length >= 500 ? ' (the latest 500)' : '' }}{{ search.query ? ` containing “${search.query}”` : '' }}
                · {{ windows[String(search.minutes)] }} · searched {{ dateTime(search.at!) }} · {{ order }}.
                SIP over TLS (5061) and WebSocket phones are encrypted and not shown.
            </div>
            <div v-if="search.messages!.length" class="d-flex gap-2">
                <Button type="button" variant="outline" size="sm" @click="copy('all', messages.map(messageText).join('\n\n'))">
                    <Check v-if="copied === 'all'" class="icon" /><Copy v-else class="icon" /> {{ copied === 'all' ? 'Copied' : 'Copy all messages' }}
                </Button>
            </div>
            <p v-if="!search.messages!.length" class="text-secondary mb-0">
                Nothing found.
                <template v-if="search.query">If a device should be connecting from that address, its packets aren't reaching this server: check its settings and network.</template>
                <template v-if="!search.files"> There are no capture files for this period{{ search.captures ? '' : ' (call captures are off)' }}.</template>
            </p>
            <div v-else class="card">
                <div class="list-group list-group-flush">
                    <div v-for="(m, i) in messages" :key="`${id(m)}|${i}`" class="list-group-item py-2">
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <span class="font-monospace small text-secondary">{{ time(m.time) }}</span>
                            <Badge :variant="variant(m.summary)" class="font-monospace">{{ m.summary.replace(/ SIP\/2\.0$/, '').slice(0, 80) }}</Badge>
                            <span class="font-monospace small">{{ m.from }} → {{ m.to }}</span>
                            <span class="small text-secondary">{{ m.transport }}</span>
                            <span class="ms-auto d-flex gap-1">
                                <Button type="button" variant="ghost" size="sm" @click="toggle(m)">{{ open.has(id(m)) ? 'Hide message' : 'Show message' }}</Button>
                                <Button type="button" variant="ghost" size="sm" :aria-label="'Copy this message'" @click="copy(id(m), messageText(m))">
                                    <Check v-if="copied === id(m)" class="icon" /><Copy v-else class="icon" />
                                </Button>
                            </span>
                        </div>
                        <p v-if="m.why" class="small text-danger mb-0 mt-1">{{ m.why }}</p>
                        <pre v-if="open.has(id(m))" class="ss-ai-code mt-2 mb-0" style="user-select: text">{{ m.text }}</pre>
                    </div>
                </div>
            </div>
        </section>

        <!-- FreeSWITCH log -->
        <section v-else-if="search?.state === 'done' && search.source === 'freeswitch'" class="ss-stack-2">
            <div class="small text-secondary">
                {{ search.lines!.length }} line(s){{ search.query ? ` containing “${search.query}”` : '' }} · {{ windows[String(search.minutes)] }} · searched {{ dateTime(search.at!) }} · {{ order }}.
            </div>
            <div v-if="!search.readable" class="alert alert-danger mb-0">The FreeSWITCH log can't be read on this server.</div>
            <p v-else-if="!search.lines!.length" class="text-secondary mb-0">Nothing found.</p>
            <template v-else>
                <div class="d-flex gap-2">
                    <Button type="button" variant="outline" size="sm" @click="copy('lines', lines.join('\n'))">
                        <Check v-if="copied === 'lines'" class="icon" /><Copy v-else class="icon" /> {{ copied === 'lines' ? 'Copied' : 'Copy all lines' }}
                    </Button>
                </div>
                <pre class="ss-ai-code mb-0" style="max-height: 70vh; overflow: auto; user-select: text">{{ lines.join('\n') }}</pre>
            </template>
        </section>
    </div>
</template>
