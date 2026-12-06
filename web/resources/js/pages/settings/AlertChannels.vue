<script setup lang="ts">
/**
 * Settings → Alert channels: post alerts to Slack, Microsoft Teams or any
 * webhook, as well as by email. Saving or testing a channel sends a test
 * message from the server's queue; the page checks for the result.
 */
import { Head, router, usePoll } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import AlertChannelController from '@/actions/App/Http/Controllers/Settings/AlertChannelController';
import ChannelForm from '@/components/alerts/ChannelForm.vue';
import type { Channel, ChannelType } from '@/components/alerts/types';
import Heading from '@/components/Heading.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { dateTime } from '@/lib/format';
import { index } from '@/routes/alert-channels';

const props = defineProps<{ channels: Channel[]; types: Record<ChannelType, string>; severities: Record<string, string> }>();

defineOptions({ layout: { breadcrumbs: [{ title: 'Alert channels', href: index() }] } });

const editing = ref<number | null>(null);
const adding = ref(props.channels.length === 0);
const shown = ref<Set<number>>(new Set());

const checking = computed(() => props.channels.some((c) => c.status?.checking));
const { start, stop } = usePoll(2000, { only: ['channels'] }, { autoStart: false });
watch(checking, (c) => (c ? start() : stop()), { immediate: true });

function test(c: Channel) {
    router.post(AlertChannelController.sendTest.url(c.id), {}, { preserveScroll: true });
}
function remove(c: Channel) {
    if (confirm(`Remove the channel ${c.name}? Alerts stop being posted there.`)) {
        router.delete(AlertChannelController.destroy.url(c.id), { preserveScroll: true });
    }
}
function reveal(c: Channel) {
    shown.value.has(c.id) ? shown.value.delete(c.id) : shown.value.add(c.id);
}
</script>

<template>
    <Head title="Alert channels" />

    <h1 class="visually-hidden">Alert channels</h1>

    <div class="ss-stack-4">
        <Heading
            variant="small"
            title="Alert channels"
            description="Post alerts to Slack, Microsoft Teams or your own system (a webhook), as well as by email. Each new alert is posted once, and optionally again when it's resolved. Choose the alerts on the Alerts page."
        />

        <section v-for="c in channels" :key="c.id" class="card card-body ss-stack-3">
            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                <div>
                    <h2 class="h3 mb-0">{{ c.name }}</h2>
                    <div class="small text-secondary">
                        {{ types[c.type] }} · {{ severities[c.min_severity] }}{{ c.notify_resolved ? ', and when resolved' : '' }} ·
                        <span class="font-monospace">{{ c.url_hint }}</span>
                    </div>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <Badge v-if="!c.enabled" variant="secondary">Off</Badge>
                    <Badge v-if="c.status?.checking" variant="secondary"><Spinner class="me-1" /> Testing…</Badge>
                    <Badge v-else-if="c.status?.ok" variant="success">Working</Badge>
                    <Badge v-else-if="c.status" variant="destructive">Not working</Badge>
                </div>
            </div>

            <p v-if="c.status && !c.status.checking" class="small mb-0" :class="c.status.ok ? 'text-secondary' : 'text-danger'">
                Last message: {{ c.status.message }} <span class="text-secondary">({{ dateTime(c.status.at) }})</span>
            </p>

            <div v-if="c.type === 'webhook' && c.secret" class="small text-secondary ss-stack-1">
                <div>
                    Signing secret:
                    <span class="font-monospace text-body">{{ shown.has(c.id) ? c.secret : '••••••••••••' + c.secret.slice(-4) }}</span>
                    <button type="button" class="btn btn-link btn-sm p-0 ms-2 align-baseline" @click="reveal(c)">{{ shown.has(c.id) ? 'Hide' : 'Show' }}</button>
                </div>
                <div>
                    Each request has <code>X-Junction-Timestamp</code> and <code>X-Junction-Signature: sha256=…</code>, the HMAC-SHA256 of
                    <code>timestamp + "." + body</code> with this secret. <code>X-Junction-Event</code> is alert.opened, alert.resolved or alert.test.
                </div>
            </div>

            <ChannelForm v-if="editing === c.id" :channel="c" :types="types" :severities="severities" @done="editing = null" />
            <div v-else class="d-flex flex-wrap gap-2">
                <Button type="button" variant="outline" @click="editing = c.id">Edit</Button>
                <Button type="button" variant="outline" :disabled="c.status?.checking" @click="test(c)">Send a test</Button>
                <Button type="button" variant="ghost" class="text-danger" @click="remove(c)">Remove</Button>
            </div>
        </section>

        <section class="card card-body ss-stack-3">
            <h2 class="h3 mb-0">Add a channel</h2>
            <ChannelForm v-if="adding" :types="types" :severities="severities" @done="adding = channels.length === 0" />
            <div v-else><Button type="button" variant="outline" @click="adding = true">Add a channel</Button></div>
        </section>
    </div>
</template>
