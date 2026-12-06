<script setup lang="ts">
/**
 * Settings → STIR/SHAKEN: on/off, the signing certificate (key write-only) and
 * its public URL, and the trusted roots for verifying. Customers are set to be
 * signed or verified on their own form.
 */
import { Form, Head, Link } from '@inertiajs/vue3';
import { ref } from 'vue';
import StirShakenController from '@/actions/App/Http/Controllers/Settings/StirShakenController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { dateTime } from '@/lib/format';
import { index as customerList } from '@/routes/accounts';
import { edit } from '@/routes/stir-shaken';

type Cert = { subject: string; issuer: string; valid_from: string | null; valid_to: string | null; expired: boolean };

const props = defineProps<{
    available: boolean;
    settings: { enabled: boolean; x5u: string; certificate: string; has_key: boolean; roots: string };
    certificate: Cert | null;
    roots: Cert[];
    signing: boolean;
    verifying: boolean;
    restartNeeded: boolean | null;
    customers: { signed: number; verified: number };
}>();

defineOptions({ layout: { breadcrumbs: [{ title: 'STIR/SHAKEN', href: edit() }] } });

const on = ref(props.settings.enabled);
const x5uPlaceholder = 'https://certs.example.com/shaken.pem';
const signingHelp =
    'Your STIR/SHAKEN certificate (from an STI-CA, for your SPC token), its private key, and the https:// address where you publish it (the x5u URL your carriers fetch it from).';
</script>

<template>
    <Head title="STIR/SHAKEN" />

    <h1 class="visually-hidden">STIR/SHAKEN</h1>

    <Form v-bind="StirShakenController.update.form()" class="ss-stack-4 ss-maxw-3xl" v-slot="{ errors, processing }">
        <div class="ss-stack-3">
            <div class="d-flex align-items-start justify-content-between gap-3">
                <Heading
                    variant="small"
                    title="STIR/SHAKEN"
                    description="Sign the calls your customers send with your certificate, and check the signatures on calls they send you. Optional: the switch works the same without it."
                />
                <Badge :variant="settings.enabled ? 'default' : 'secondary'">{{ settings.enabled ? 'On' : 'Off' }}</Badge>
            </div>

            <p v-if="!available" class="rounded border border-warning p-2 mb-0">
                This server's FreeSWITCH was built without STIR/SHAKEN support (the libstirshaken library didn't build or was skipped with
                <code>SS_STIR_SHAKEN=no</code>). Re-run the installer to add it; the installer log says why it failed.
            </p>

            <div class="ss-grid gap-2 ss-cols-md-2">
                <label class="card card-body d-flex flex-row gap-2 mb-0" :class="{ 'border-primary': on, 'opacity-50': !available }">
                    <input type="radio" name="enabled" value="1" :checked="on" :disabled="!available" class="form-check-input m-0 mt-1 flex-shrink-0" @change="on = true" />
                    <span class="ss-stack-1">
                        <span class="fw-medium">On</span>
                        <span class="small text-secondary">Customers set to an attestation are signed, and customers set to verify are checked.</span>
                    </span>
                </label>
                <label class="card card-body d-flex flex-row gap-2 mb-0" :class="{ 'border-primary': !on }">
                    <input type="radio" name="enabled" value="0" :checked="!on" class="form-check-input m-0 mt-1 flex-shrink-0" @change="on = false" />
                    <span class="ss-stack-1">
                        <span class="fw-medium">Off</span>
                        <span class="small text-secondary">
                            Nothing is signed or checked. Identity headers your customers send still go to your carriers unchanged.
                        </span>
                    </span>
                </label>
            </div>
            <InputError :message="errors.enabled" />

            <p v-if="settings.enabled && restartNeeded" class="rounded border border-warning p-2 mb-0">
                <strong>Restart FreeSWITCH to load the new certificate or roots.</strong> It reads them when it starts, so do it at a quiet time
                (calls in progress are dropped): <code>sudo systemctl restart freeswitch</code>.
            </p>
            <p v-if="settings.enabled" class="small text-secondary mb-0">
                {{ customers.signed }} customer{{ customers.signed === 1 ? ' is' : 's are' }} set to be signed and {{ customers.verified }} to be
                verified. Set this on each <Link :href="customerList()">customer</Link>'s form.
            </p>
        </div>

        <section class="ss-stack-3">
            <div class="d-flex align-items-start justify-content-between gap-3">
                <Heading
                    variant="small"
                    title="Signing"
                    :description="signingHelp"
                />
                <Badge :variant="signing ? 'default' : 'secondary'">{{ signing ? 'Set up' : 'Not set up' }}</Badge>
            </div>

            <div v-if="certificate" class="small">
                <div>
                    <span class="text-secondary">Certificate:</span> {{ certificate.subject }} <span class="text-secondary">issued by</span>
                    {{ certificate.issuer }}
                </div>
                <div :class="certificate.expired ? 'text-danger' : ''">
                    <span class="text-secondary">Valid until:</span> {{ dateTime(certificate.valid_to) }}{{ certificate.expired ? ' (expired)' : '' }}
                </div>
            </div>

            <div class="ss-grid gap-1">
                <Label for="x5u">Certificate URL (x5u)</Label>
                <Input id="x5u" name="x5u" :default-value="settings.x5u" :placeholder="x5uPlaceholder" autocapitalize="none" class="font-monospace" />
                <InputError :message="errors.x5u" />
            </div>
            <div class="ss-grid gap-1">
                <Label for="certificate">Certificate (PEM: yours first, then the intermediate)</Label>
                <textarea id="certificate" name="certificate" rows="5" class="form-control font-monospace small" spellcheck="false">{{
                    settings.certificate
                }}</textarea>
                <InputError :message="errors.certificate" />
            </div>
            <div class="ss-grid gap-1">
                <Label for="private_key">Private key (PEM, EC P-256)</Label>
                <textarea
                    id="private_key"
                    name="private_key"
                    rows="4"
                    class="form-control font-monospace small"
                    spellcheck="false"
                    autocomplete="off"
                    :placeholder="settings.has_key ? 'Saved (leave empty to keep it)' : '-----BEGIN EC PRIVATE KEY-----'"
                ></textarea>
                <p class="small text-secondary mb-0">Stored encrypted and never shown again. Clear all three fields to stop signing.</p>
                <InputError :message="errors.private_key" />
            </div>
        </section>

        <section class="ss-stack-3">
            <div class="d-flex align-items-start justify-content-between gap-3">
                <Heading
                    variant="small"
                    title="Verifying"
                    description="The certificate authorities you trust: the STI-PA's list of approved STI-CA root certificates, in PEM format. Without them nothing is verified."
                />
                <Badge :variant="verifying ? 'default' : 'secondary'">{{ verifying ? `${roots.length} roots` : 'Not set up' }}</Badge>
            </div>
            <ul v-if="roots.length" class="small mb-0 ps-3">
                <li v-for="(r, i) in roots" :key="i" :class="r.expired ? 'text-danger' : ''">
                    {{ r.subject }} <span class="text-secondary">until {{ dateTime(r.valid_to) }}</span>{{ r.expired ? ' (expired)' : '' }}
                </li>
            </ul>
            <div class="ss-grid gap-1">
                <Label for="roots">Trusted root certificates</Label>
                <textarea id="roots" name="roots" rows="5" class="form-control font-monospace small" spellcheck="false">{{ settings.roots }}</textarea>
                <p class="small text-secondary mb-0">
                    Checking a call fetches the caller's certificate from its x5u URL, which can add a moment to call setup.
                </p>
                <InputError :message="errors.roots" />
            </div>
        </section>

        <div>
            <Button :disabled="processing">Save</Button>
        </div>
    </Form>
</template>
