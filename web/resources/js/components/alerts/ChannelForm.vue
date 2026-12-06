<script setup lang="ts">
/**
 * Add or edit an alert channel (Settings → Alert channels). The webhook
 * address is write-only: when editing, leave it blank to keep the saved one.
 */
import { useForm } from '@inertiajs/vue3';
import AlertChannelController from '@/actions/App/Http/Controllers/Settings/AlertChannelController';
import type { Channel, ChannelType } from '@/components/alerts/types';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { selectClass } from '@/lib/ui';

const props = defineProps<{ channel?: Channel; types: Record<ChannelType, string>; severities: Record<string, string> }>();
const emit = defineEmits<{ done: [] }>();

const form = useForm({
    name: props.channel?.name ?? '',
    type: (props.channel?.type ?? 'slack') as ChannelType,
    url: '',
    enabled: props.channel?.enabled ?? true,
    min_severity: props.channel?.min_severity ?? 'warning',
    notify_resolved: props.channel?.notify_resolved ?? true,
    new_secret: false,
});

const help: Record<ChannelType, string> = {
    slack: 'In Slack, add the Incoming Webhooks app (or your own Slack app with incoming webhooks), pick the channel, and copy its Webhook URL (https://hooks.slack.com/services/…).',
    teams: 'In Teams, open the channel’s ⋯ menu → Workflows → “Post to a channel when a webhook request is received”, finish the steps and copy the address it gives you.',
    webhook: 'Junction POSTs each alert as JSON to this address. Requests are signed so you can check they came from this switch (see below once saved).',
};

const urlPlaceholder = props.channel ? `Saved (${props.channel.url_hint}); paste a new address to replace it` : 'https://…';

function submit() {
    const opts = { preserveScroll: true, onSuccess: () => emit('done') };
    if (props.channel) {
        form.transform(({ type: _type, ...rest }) => rest).put(AlertChannelController.update.url(props.channel.id), opts);
    } else {
        form.transform(({ new_secret: _s, ...rest }) => rest).post(AlertChannelController.store.url(), { ...opts, onSuccess: () => (form.reset(), emit('done')) });
    }
}
</script>

<template>
    <form class="ss-grid gap-3 ss-cols-sm-2" @submit.prevent="submit">
        <div class="ss-grid gap-1">
            <Label :for="`ch_name_${channel?.id ?? 'new'}`">Name</Label>
            <Input :id="`ch_name_${channel?.id ?? 'new'}`" v-model="form.name" maxlength="64" placeholder="e.g. NOC Slack" />
            <InputError :message="form.errors.name" />
        </div>
        <div class="ss-grid gap-1">
            <Label :for="`ch_type_${channel?.id ?? 'new'}`">Type</Label>
            <select :id="`ch_type_${channel?.id ?? 'new'}`" v-model="form.type" :class="selectClass" :disabled="!!channel">
                <option v-for="(label, t) in types" :key="t" :value="t">{{ label }}</option>
            </select>
            <InputError :message="form.errors.type" />
        </div>
        <div class="ss-grid gap-1 ss-span-sm-2">
            <Label :for="`ch_url_${channel?.id ?? 'new'}`">Webhook address</Label>
            <Input :id="`ch_url_${channel?.id ?? 'new'}`" v-model="form.url" type="password" autocomplete="off" class="font-monospace" maxlength="1000"
                :placeholder="urlPlaceholder" />
            <InputError :message="form.errors.url" />
            <span class="small text-secondary">{{ help[form.type] }}</span>
        </div>
        <div class="ss-grid gap-1">
            <Label :for="`ch_sev_${channel?.id ?? 'new'}`">Send</Label>
            <select :id="`ch_sev_${channel?.id ?? 'new'}`" v-model="form.min_severity" :class="selectClass">
                <option v-for="(label, s) in severities" :key="s" :value="s">{{ label }}</option>
            </select>
        </div>
        <div class="d-flex flex-column justify-content-end gap-2 small">
            <label class="d-flex align-items-center gap-2">
                <input v-model="form.notify_resolved" type="checkbox" class="form-check-input m-0" /> Also post when an alert is resolved
            </label>
            <label class="d-flex align-items-center gap-2">
                <input v-model="form.enabled" type="checkbox" class="form-check-input m-0" /> On
            </label>
            <label v-if="channel?.type === 'webhook'" class="d-flex align-items-center gap-2">
                <input v-model="form.new_secret" type="checkbox" class="form-check-input m-0" /> Make a new signing secret (the old one stops working)
            </label>
        </div>
        <div class="d-flex flex-wrap gap-2 ss-span-sm-2">
            <Button type="submit" :disabled="form.processing">{{ channel ? 'Save and test' : 'Add and test' }}</Button>
            <Button v-if="channel" type="button" variant="ghost" @click="emit('done')">Cancel</Button>
        </div>
    </form>
</template>
