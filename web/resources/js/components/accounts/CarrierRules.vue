<script setup lang="ts">
/**
 * Carriers → a carrier → Carrier rules: change the number sent to this carrier
 * only. A rule matches a dialled number that starts with Cut (blank: any) and
 * is within the length limits; Cut is replaced by Add. The longest matching Cut
 * wins and replaces the carrier's "strip digits"; its tech prefix still goes in
 * front. Same logic as softswitch_route(), which applies them on the next call.
 */
import { Form, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { Pencil, Trash2 } from '@lucide/vue';
import CarrierRuleController from '@/actions/App/Http/Controllers/Admin/CarrierRuleController';
import CarrierRuleFields from '@/components/accounts/CarrierRuleFields.vue';
import type { CarrierRuleValues } from '@/components/accounts/CarrierRuleFields.vue';
import Heading from '@/components/Heading.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useAccess } from '@/composables/useAccess';

export type CarrierRule = CarrierRuleValues & { id: number };

const props = defineProps<{ accountId: number; rules: CarrierRule[]; techPrefix: string; stripDigits: number }>();

// Billing and read-only admins see the rules but can't change them (routing area).
const canEdit = useAccess().can('routing', true);

const editing = ref<CarrierRule | null>(null);
const editOpen = computed({ get: () => editing.value !== null, set: (open: boolean) => !open && (editing.value = null) });

function matches(r: CarrierRule, num: string): boolean {
    return r.enabled && num.startsWith(r.cut_digits)
        && (r.min_length === null || num.length >= r.min_length)
        && (r.max_length === null || num.length <= r.max_length);
}

/** The rule that applies (rules arrive longest Cut first, as they're checked) and the number sent. */
function send(num: string): { rule: CarrierRule | undefined; sent: string } {
    const rule = props.rules.find((r) => matches(r, num));
    const body = rule ? rule.add_digits + num.slice(rule.cut_digits.length) : num.slice(props.stripDigits);

    return { rule, sent: props.techPrefix + body };
}

function lengths(r: CarrierRule): string {
    if (r.min_length === null && r.max_length === null) return 'any';
    if (r.min_length === r.max_length) return `${r.min_length}`;
    if (r.max_length === null) return `${r.min_length}+`;
    if (r.min_length === null) return `up to ${r.max_length}`;

    return `${r.min_length}–${r.max_length}`;
}

/** A sample dialled number the rule matches, e.g. 18685551234 for Cut 1868. */
function example(r: CarrierRule): string {
    const len = r.min_length ?? r.max_length ?? (r.cut_digits.length > 0 && r.cut_digits.length <= 3 ? r.cut_digits.length : Math.max(11, r.cut_digits.length + 4));

    return (r.cut_digits + '5551234567890123456789012345678901').slice(0, Math.max(len, r.cut_digits.length));
}

const tryNumber = ref('');
const tried = computed(() => {
    const num = tryNumber.value.replace(/\D/g, '');

    return num === '' ? null : { num, ...send(num) };
});

function toggle(r: CarrierRule) {
    router.put(CarrierRuleController.update.url([props.accountId, r.id]), { enabled: !r.enabled }, { preserveScroll: true });
}
</script>

<template>
    <section class="ss-stack-3">
        <Heading
            variant="small"
            title="Carrier rules"
            description="Change the number sent to this carrier only. When a dialled number starts with Cut and its length is within the limits, Cut is replaced by Add. If several rules match, the longest Cut wins. A rule replaces the carrier's strip digits; its tech prefix is still added. Calls are still rated on the number dialled."
        />
        <div class="card table-responsive">
            <table class="table table-vcenter card-table table-tight">
                <thead>
                    <tr>
                        <th class="w-1">On</th>
                        <th>Name</th>
                        <th>Cut</th>
                        <th>Add</th>
                        <th>Length</th>
                        <th>Example</th>
                        <th class="w-1"></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="r in rules" :key="r.id" :class="{ 'opacity-50': !r.enabled }">
                        <td>
                            <div class="form-check form-switch m-0">
                                <input type="checkbox" class="form-check-input" :checked="r.enabled" :disabled="!canEdit" :aria-label="`${r.enabled ? 'Disable' : 'Enable'} ${r.name}`" @change="toggle(r)" />
                            </div>
                        </td>
                        <td>{{ r.name }} <Badge v-if="!r.enabled" variant="secondary" class="ms-1">disabled</Badge></td>
                        <td class="font-monospace">{{ r.cut_digits || '—' }}</td>
                        <td class="font-monospace">{{ r.add_digits || '—' }}</td>
                        <td class="tabular-nums">{{ lengths(r) }}</td>
                        <td class="font-monospace small text-nowrap">{{ example(r) }} → {{ r.add_digits + example(r).slice(r.cut_digits.length) }}</td>
                        <td class="text-end text-nowrap">
                            <template v-if="canEdit">
                            <Button size="sm" variant="ghost" type="button" :aria-label="`Edit ${r.name}`" @click="editing = r"><Pencil class="icon" /></Button>
                            <Form v-bind="CarrierRuleController.destroy.form([accountId, r.id])" :options="{ preserveScroll: true }" class="d-inline" v-slot="{ processing }">
                                <Button size="sm" variant="ghost" :disabled="processing" :aria-label="`Remove ${r.name}`"><Trash2 class="icon" /></Button>
                            </Form>
                            </template>
                        </td>
                    </tr>
                    <tr v-if="rules.length === 0">
                        <td colspan="7" class="text-center text-secondary">No carrier rules: numbers are sent as dialled (after the carrier's strip digits and tech prefix).</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div class="ss-grid gap-1">
            <Label for="carrier_rule_try">Try a number</Label>
            <div class="ss-grid gap-2 ss-gtc-sm-1fr-1fr-auto align-items-sm-center">
                <Input id="carrier_rule_try" v-model="tryNumber" inputmode="tel" class="font-monospace" placeholder="As dialled, e.g. 18685551234" />
                <span v-if="tried" class="small">
                    Sent as <span class="font-monospace fw-medium">{{ tried.sent }}</span>
                    <span class="text-secondary">({{ tried.rule ? `rule ${tried.rule.name}` : 'no rule matches' }})</span>
                </span>
            </div>
        </div>

        <details v-if="canEdit" class="card card-body">
            <summary class="fw-medium">Add carrier rule</summary>
            <p class="small text-secondary mt-2 mb-0">
                Examples: <b>Support</b>, Cut <span class="font-monospace">611</span>, Add <span class="font-monospace">19058507060</span>, Max length 3 (only 611 itself).
                <b>Trinidad</b>, Cut <span class="font-monospace">1868</span>, Add <span class="font-monospace">0111868</span>.
                <b>10 digits</b>, Cut blank, Add <span class="font-monospace">1</span>, Min and Max length 10.
            </p>
            <Form v-bind="CarrierRuleController.store.form(accountId)" reset-on-success :options="{ preserveScroll: true }" class="mt-3 ss-stack-3" v-slot="{ errors, processing }">
                <CarrierRuleFields :errors="errors" id-prefix="new_rule" />
                <div><Button :disabled="processing">Add carrier rule</Button></div>
            </Form>
        </details>

        <Dialog v-model:open="editOpen">
            <DialogContent>
                <Form
                    v-if="editing"
                    :key="editing.id"
                    v-bind="CarrierRuleController.update.form([accountId, editing.id])"
                    :options="{ preserveScroll: true }"
                    @success="editing = null"
                    v-slot="{ errors, processing }"
                >
                    <DialogHeader>
                        <DialogTitle>Edit carrier rule</DialogTitle>
                        <DialogDescription>Applies from the next call to this carrier.</DialogDescription>
                    </DialogHeader>
                    <CarrierRuleFields :rule="editing" :errors="errors" id-prefix="edit_rule" />
                    <DialogFooter class="mt-3">
                        <DialogClose as-child><Button variant="outline" type="button">Cancel</Button></DialogClose>
                        <Button type="submit" :disabled="processing">Save</Button>
                    </DialogFooter>
                </Form>
            </DialogContent>
        </Dialog>
    </section>
</template>
