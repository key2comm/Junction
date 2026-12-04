<script setup lang="ts">
/**
 * Call records → a call → Diagnose with AI (its own tab). Choose ChatGPT or
 * Claude (whichever have a key), say what was reported, and the AI reads the
 * call record, media statistics and SIP capture and writes a report. Follow-up
 * questions continue the conversation. Answers come from a queued job: the
 * page checks every few seconds while one is being written.
 */
import { Head, Link, router, useForm, usePoll } from '@inertiajs/vue3';
import { Loader2, RotateCcw, Sparkles } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import CdrAiController from '@/actions/App/Http/Controllers/Admin/CdrAiController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { dateTime } from '@/lib/format';
import { renderMarkdown } from '@/lib/markdown';
import { show as showCdr } from '@/routes/cdrs';
import { show as aiShow } from '@/routes/cdrs/ai';

type Message = { role: 'user' | 'assistant'; content: string; at: string };
type Diagnosis = {
    id: number;
    provider: string;
    label: string;
    model: string;
    status: 'thinking' | 'done' | 'failed';
    messages: Message[];
    error: string | null;
    usage: { input: number; output: number } | null;
    created_at: string;
    user: string | null;
};

const props = defineProps<{
    cdr: { id: number; uuid: string; caller: string | null; callee: string; destination: string | null; started_at: string; billsec: number;
        sip_code: number | null; hangup_cause: string | null; has_pcap: boolean; has_media: boolean };
    providers: { id: string; label: string; company: string; model: string }[];
    diagnoses: Diagnosis[];
    open: number | null;
}>();

defineOptions({
    layout: (p: { cdr: { id: number } }) => ({
        breadcrumbs: [
            { title: `Call #${p.cdr.id}`, href: showCdr(p.cdr.id) },
            { title: 'Diagnose with AI', href: aiShow(p.cdr.id) },
        ],
    }),
});

const current = computed(() => props.diagnoses.find((d) => d.id === props.open) ?? null);
// New diagnosis: shown when there is none yet, or on request.
const starting = ref(props.diagnoses.length === 0);
const form = useForm({ provider: props.providers[0]?.id ?? '', notes: '' });
const followUp = useForm({ message: '' });

const thinking = computed(() => props.diagnoses.some((d) => d.status === 'thinking'));
const { start, stop } = usePoll(3000, { only: ['diagnoses'] }, { autoStart: false });
watch(thinking, (on) => (on ? start() : stop()), { immediate: true });

function diagnose() {
    form.post(CdrAiController.store.url(props.cdr.id), { preserveScroll: true, onSuccess: () => { starting.value = false; form.reset('notes'); } });
}
function ask() {
    if (!current.value) return;
    followUp.post(CdrAiController.reply.url([props.cdr.id, current.value.id]), { preserveScroll: true, onSuccess: () => followUp.reset() });
}
function retry() {
    if (current.value) router.post(CdrAiController.retry.url([props.cdr.id, current.value.id]), {}, { preserveScroll: true });
}
const tokens = (d: Diagnosis) => (d.usage ? `${(d.usage.input + d.usage.output).toLocaleString()} tokens` : '');
</script>

<template>
    <Head :title="`AI diagnosis · Call #${cdr.id}`" />

    <div class="ss-maxw-4xl ss-stack-4">
        <div class="d-flex flex-wrap align-items-start justify-content-between gap-2">
            <Heading
                title="Diagnose with AI"
                :description="`${cdr.caller ?? 'Unknown'} → ${cdr.destination ?? cdr.callee} · ${dateTime(cdr.started_at)} · ${cdr.billsec}s${cdr.sip_code ? ` · SIP ${cdr.sip_code}` : ''}${cdr.hangup_cause ? ` · ${cdr.hangup_cause}` : ''}`"
            />
            <Button v-if="diagnoses.length && !starting && providers.length" variant="outline" @click="starting = true"><Sparkles class="icon" /> New diagnosis</Button>
        </div>

        <p class="small text-secondary mb-0">
            The AI is sent this call's record, its media statistics{{ cdr.has_media ? '' : ' (none recorded for this call)' }} and its SIP messages{{
                cdr.has_pcap ? '' : ' (no capture for this call)' }}, including phone numbers and IP addresses. Nothing is sent until you press Diagnose.
        </p>

        <div v-if="!providers.length" class="alert alert-warning mb-0">No AI API key is saved. An admin adds one in Settings → API Keys.</div>

        <!-- Start a diagnosis -->
        <form v-if="starting && providers.length" class="card card-body ss-stack-3" @submit.prevent="diagnose">
            <div v-if="providers.length > 1" class="ss-grid gap-1">
                <Label>Ask</Label>
                <div class="btn-group w-auto" role="group" aria-label="AI">
                    <template v-for="p in providers" :key="p.id">
                        <input :id="`provider_${p.id}`" v-model="form.provider" type="radio" class="btn-check" :value="p.id" />
                        <label class="btn btn-outline-primary" :for="`provider_${p.id}`">{{ p.label }}</label>
                    </template>
                </div>
            </div>
            <p v-else class="mb-0">Asking <strong>{{ providers[0].label }}</strong> <span class="text-secondary small">({{ providers[0].model }})</span>.</p>
            <div class="ss-grid gap-1">
                <Label for="notes">What was reported?</Label>
                <textarea id="notes" v-model="form.notes" class="form-control" rows="4" maxlength="4000"
                    placeholder="e.g. The customer says they could hear the other side but the called party heard nothing." />
                <InputError :message="form.errors.notes || form.errors.provider" />
            </div>
            <div class="d-flex gap-2">
                <Button type="submit" :disabled="form.processing"><Sparkles class="icon" /> Diagnose</Button>
                <Button v-if="diagnoses.length" type="button" variant="ghost" @click="starting = false">Cancel</Button>
            </div>
        </form>

        <!-- Earlier diagnoses of this call -->
        <div v-if="diagnoses.length > 1" class="d-flex flex-wrap gap-1">
            <Link v-for="d in diagnoses" :key="d.id" :href="aiShow(cdr.id, { query: { diagnosis: d.id } })" preserve-scroll
                class="btn btn-sm" :class="d.id === open ? 'btn-primary' : 'btn-outline-secondary'">
                {{ d.label }} · {{ dateTime(d.created_at) }}
            </Link>
        </div>

        <!-- The conversation -->
        <section v-if="current" class="ss-stack-3">
            <div class="d-flex flex-wrap align-items-center gap-2 small text-secondary">
                <Badge variant="outline">{{ current.label }}</Badge>
                <span class="font-monospace">{{ current.model }}</span>
                <span v-if="current.user">· asked by {{ current.user }}</span>
                <span v-if="tokens(current)">· {{ tokens(current) }}</span>
            </div>

            <template v-for="(m, i) in current.messages" :key="i">
                <div v-if="m.role === 'user'" class="card card-body bg-body-tertiary">
                    <div class="small text-secondary mb-1">{{ i === 0 ? 'Reported' : 'Question' }} · {{ dateTime(m.at) }}</div>
                    <div class="ss-pre-line">{{ m.content || '(Nothing described: look for anything wrong with the call.)' }}</div>
                </div>
                <div v-else class="card card-body">
                    <div class="small text-secondary mb-2">{{ current.label }} · {{ dateTime(m.at) }}</div>
                    <!-- renderMarkdown escapes everything and adds only basic formatting tags -->
                    <div class="ss-ai-answer" v-html="renderMarkdown(m.content)" />
                </div>
            </template>

            <div v-if="current.status === 'thinking'" class="d-flex align-items-center gap-2 text-secondary">
                <Loader2 class="icon spin" /> {{ current.label }} is reading the call and writing its report. This usually takes under a minute or two.
            </div>
            <div v-else-if="current.status === 'failed'" class="alert alert-danger d-flex flex-wrap align-items-center justify-content-between gap-2 mb-0">
                <span>{{ current.error }}</span>
                <Button size="sm" variant="outline" @click="retry"><RotateCcw class="icon" /> Try again</Button>
            </div>

            <form v-if="current.status !== 'thinking' && providers.some((p) => p.id === current!.provider)" class="ss-stack-2" @submit.prevent="ask">
                <Label for="follow_up">Ask a follow-up question</Label>
                <textarea id="follow_up" v-model="followUp.message" class="form-control" rows="2" maxlength="4000"
                    placeholder="e.g. What exactly should I ask the carrier to check?" />
                <InputError :message="followUp.errors.message" />
                <div><Button type="submit" :disabled="followUp.processing || !followUp.message.trim()">Ask</Button></div>
            </form>
        </section>
    </div>
</template>
