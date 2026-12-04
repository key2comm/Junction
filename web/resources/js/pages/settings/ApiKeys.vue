<script setup lang="ts">
/**
 * Settings → API Keys: the AI providers' keys (ChatGPT, Claude), used to
 * diagnose calls (Call records → a call → Diagnose with AI). A key is
 * write-only: stored encrypted, only its last 4 characters shown. Saving
 * tests it in the background; the page checks for the result.
 */
import { Form, Head, router, usePoll } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import AiKeyController from '@/actions/App/Http/Controllers/Settings/AiKeyController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { dateTime } from '@/lib/format';
import { index } from '@/routes/ai-keys';

type Provider = {
    id: 'openai' | 'anthropic';
    label: string;
    company: string;
    configured: boolean;
    key_hint: string | null;
    model: string;
    default_model: string;
    status: { ok?: boolean; message?: string; checking?: boolean; at: string } | null;
};

const props = defineProps<{ providers: Provider[] }>();

defineOptions({ layout: { breadcrumbs: [{ title: 'API Keys', href: index() }] } });

const keyPages: Record<Provider['id'], string> = {
    openai: 'platform.openai.com → API keys',
    anthropic: 'platform.claude.com → API keys',
};

const checking = computed(() => props.providers.some((p) => p.status?.checking));
const { start, stop } = usePoll(2000, { only: ['providers'] }, { autoStart: false });
watch(checking, (c) => (c ? start() : stop()), { immediate: true });

function test(p: Provider) {
    router.post(AiKeyController.test.url(p.id), {}, { preserveScroll: true });
}
function remove(p: Provider) {
    if (confirm(`Remove the ${p.label} API key? Diagnosing calls with ${p.label} stops until a key is added again.`)) {
        router.delete(AiKeyController.destroy.url(p.id), { preserveScroll: true });
    }
}
</script>

<template>
    <Head title="API Keys" />

    <h1 class="visually-hidden">API Keys</h1>

    <div class="ss-stack-4">
        <Heading
            variant="small"
            title="AI API keys"
            description="Keys for ChatGPT (OpenAI) and Claude (Anthropic), used to diagnose calls from Call records. Add one or both. Keys are stored encrypted and never shown again; usage is billed to your account with that provider."
        />

        <section v-for="p in providers" :key="p.id" class="card card-body ss-stack-3">
            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                <div>
                    <h2 class="h3 mb-0">{{ p.label }}</h2>
                    <div class="small text-secondary">{{ p.company }} · get a key at {{ keyPages[p.id] }}</div>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <Badge v-if="!p.configured" variant="secondary">Not set up</Badge>
                    <Badge v-else-if="p.status?.checking" variant="secondary"><Spinner class="me-1" /> Testing…</Badge>
                    <Badge v-else-if="p.status?.ok" variant="success">Working</Badge>
                    <Badge v-else-if="p.status && !p.status.ok" variant="destructive">Not working</Badge>
                    <Badge v-else variant="outline">Saved</Badge>
                </div>
            </div>

            <p v-if="p.configured && p.status && !p.status.checking" class="small mb-0" :class="p.status.ok ? 'text-secondary' : 'text-danger'">
                {{ p.status.message }} <span class="text-secondary">(tested {{ dateTime(p.status.at) }})</span>
            </p>

            <Form v-bind="AiKeyController.update.form(p.id)" :options="{ preserveScroll: true }" reset-on-success class="ss-grid gap-3 ss-cols-sm-2" v-slot="{ errors, processing }">
                <div class="ss-grid gap-1">
                    <Label :for="`${p.id}_key`">API key</Label>
                    <Input :id="`${p.id}_key`" name="key" type="password" autocomplete="off" class="font-monospace"
                        :placeholder="p.configured ? `Saved (ends ${p.key_hint}); paste a new key to replace it` : 'Paste the key'" />
                    <InputError :message="errors.key" />
                </div>
                <div class="ss-grid gap-1">
                    <Label :for="`${p.id}_model`">Model</Label>
                    <Input :id="`${p.id}_model`" name="model" class="font-monospace" :default-value="p.model === p.default_model ? '' : p.model" :placeholder="p.default_model" />
                    <InputError :message="errors.model" />
                    <span class="small text-secondary">Leave blank for {{ p.default_model }}.</span>
                </div>
                <div class="d-flex flex-wrap gap-2 ss-span-sm-2">
                    <Button :disabled="processing">{{ p.configured ? 'Save' : 'Save and test' }}</Button>
                    <Button v-if="p.configured" type="button" variant="outline" :disabled="p.status?.checking" @click="test(p)">Test</Button>
                    <Button v-if="p.configured" type="button" variant="ghost" class="text-danger" @click="remove(p)">Remove key</Button>
                </div>
            </Form>
        </section>
    </div>
</template>
