<script setup lang="ts">
/** The fields of a carrier rule, shared by the add form and the edit dialog. */
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

export type CarrierRuleValues = {
    enabled: boolean;
    name: string;
    cut_digits: string;
    add_digits: string;
    min_length: number | null;
    max_length: number | null;
};

defineProps<{ rule?: Partial<CarrierRuleValues>; errors: Record<string, string | undefined>; idPrefix: string }>();
</script>

<template>
    <div class="ss-grid gap-3 ss-cols-sm-2 ss-cols-md-3">
        <div class="ss-grid gap-1">
            <Label :for="`${idPrefix}_name`">Name</Label>
            <Input :id="`${idPrefix}_name`" name="name" :default-value="rule?.name ?? ''" required maxlength="100" placeholder="e.g. Support, Trinidad" />
            <InputError :message="errors.name" />
        </div>
        <div class="ss-grid gap-1">
            <Label :for="`${idPrefix}_cut`">Cut</Label>
            <Input :id="`${idPrefix}_cut`" name="cut_digits" :default-value="rule?.cut_digits ?? ''" inputmode="numeric" maxlength="32" class="font-monospace" placeholder="e.g. 1868 (blank: any number)" />
            <InputError :message="errors.cut_digits" />
        </div>
        <div class="ss-grid gap-1">
            <Label :for="`${idPrefix}_add`">Add</Label>
            <Input :id="`${idPrefix}_add`" name="add_digits" :default-value="rule?.add_digits ?? ''" maxlength="33" class="font-monospace" placeholder="e.g. 0111868" />
            <InputError :message="errors.add_digits" />
        </div>
        <div class="ss-grid gap-1">
            <Label :for="`${idPrefix}_min`">Min length</Label>
            <Input :id="`${idPrefix}_min`" name="min_length" type="number" min="1" max="32" :default-value="rule?.min_length ?? ''" placeholder="Any" />
            <InputError :message="errors.min_length" />
        </div>
        <div class="ss-grid gap-1">
            <Label :for="`${idPrefix}_max`">Max length</Label>
            <Input :id="`${idPrefix}_max`" name="max_length" type="number" min="1" max="32" :default-value="rule?.max_length ?? ''" placeholder="Any" />
            <InputError :message="errors.max_length" />
        </div>
        <label class="d-flex align-items-center gap-2 mt-sm-4">
            <input type="checkbox" name="enabled" value="1" :checked="rule?.enabled ?? true" class="form-check-input m-0" /> Enabled
        </label>
    </div>
</template>
