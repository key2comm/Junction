<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import ErrorMessagesController from '@/actions/App/Http/Controllers/Settings/ErrorMessagesController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { audio, edit } from '@/routes/error-messages';

type Message = {
    reason: string;
    label: string;
    sip: number;
    when: string;
    builtin: string;
    mode: 'builtin' | 'custom' | 'off';
    has_file: boolean;
};

defineProps<{ answer: boolean; messages: Message[] }>();

defineOptions({ layout: { breadcrumbs: [{ title: 'Error messages', href: edit() }] } });
</script>

<template>
    <Head title="Error messages" />

    <h1 class="visually-hidden">Error messages</h1>

    <div class="ss-stack-4 ss-maxw-3xl">
        <Heading
            variant="small"
            title="Error messages"
            description="What a caller hears when a call to one of your DIDs is refused, or when a customer calls a destination its dialing rules don't allow. Customer calls refused for other reasons get the SIP error only, so their carriers can try another route right away."
        />

        <Form v-bind="ErrorMessagesController.playback.form()" class="card card-body ss-stack-3" v-slot="{ errors, processing }">
            <div>
                <h2 class="fs-3 fw-semibold mb-1">How messages play</h2>
                <p class="small text-secondary mb-0">The call record shows a refused call either way, with its reason and SIP error.</p>
            </div>
            <div class="ss-stack-2">
                <label class="form-check mb-0">
                    <input type="radio" name="answer" value="1" class="form-check-input" :checked="answer" />
                    <span class="form-check-label">
                        Answer the call, wait a second, play the message, then hang up
                        <span class="d-block small text-secondary">Every carrier passes the message on. The caller's phone company sees a short answered call.</span>
                    </span>
                </label>
                <label class="form-check mb-0">
                    <input type="radio" name="answer" value="0" class="form-check-input" :checked="!answer" />
                    <span class="form-check-label">
                        Play it before answering (early media), then send the SIP error
                        <span class="d-block small text-secondary">The call is never answered, but many carriers ignore early media: the caller hears ringing instead, and the carrier may retry the call.</span>
                    </span>
                </label>
                <InputError :message="errors.answer" />
            </div>
            <div>
                <Button :disabled="processing">Save</Button>
            </div>
        </Form>

        <Form
            v-for="m in messages"
            :key="m.reason"
            v-bind="ErrorMessagesController.update.form(m.reason)"
            class="card card-body ss-stack-3"
            v-slot="{ errors, processing, progress }"
        >
            <div>
                <h2 class="fs-3 fw-semibold mb-1">
                    {{ m.label }} <span class="badge bg-secondary-lt ms-1">SIP {{ m.sip }}</span>
                    <code class="small text-secondary ms-1">{{ m.reason }}</code>
                </h2>
                <p class="small text-secondary mb-0">{{ m.when }}</p>
            </div>

            <div class="ss-stack-2">
                <label class="form-check mb-0">
                    <input type="radio" name="mode" value="builtin" class="form-check-input" :checked="m.mode === 'builtin'" />
                    <span class="form-check-label">Built-in message: <em>“{{ m.builtin }}”</em></span>
                </label>
                <label class="form-check mb-0">
                    <input type="radio" name="mode" value="custom" class="form-check-input" :checked="m.mode === 'custom'" />
                    <span class="form-check-label">My recording</span>
                </label>
                <label class="form-check mb-0">
                    <input type="radio" name="mode" value="off" class="form-check-input" :checked="m.mode === 'off'" />
                    <span class="form-check-label">No message (the SIP error only)</span>
                </label>
                <InputError :message="errors.mode" />
            </div>

            <div class="ss-stack-2">
                <audio v-if="m.has_file" :src="audio.url(m.reason)" controls preload="none" class="w-100 ss-maxw-md"></audio>
                <input type="file" name="file" accept=".wav,audio/wav,audio/x-wav" class="form-control" :aria-label="`Recording for ${m.label}`" />
                <p class="small text-secondary mb-0">
                    {{ m.has_file ? 'Upload a new WAV to replace the recording.' : 'A WAV file (PCM, 8-48 kHz, up to 10 MB). Choose “My recording” to use it.' }}
                </p>
                <progress v-if="progress" :value="progress.percentage" max="100" class="w-100">{{ progress.percentage }}%</progress>
                <InputError :message="errors.file" />
            </div>

            <div>
                <Button :disabled="processing">Save</Button>
            </div>
        </Form>
    </div>
</template>
