<script setup lang="ts">
/**
 * Routing → Device status: every device reached over a SIP trunk (username &
 * password), and whether it is registered with the switch right now.
 */
import { Head, Link, usePoll } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import Heading from '@/components/Heading.vue';
import { Badge } from '@/components/ui/badge';
import { Input } from '@/components/ui/input';
import { dateTime } from '@/lib/format';
import { selectClass } from '@/lib/ui';
import { show as showAccount } from '@/routes/accounts';
import { edit, index as endpointsIndex } from '@/routes/endpoints';
import { index } from '@/routes/device-status';

type Registration = { transport: string | null; ip: string | null; port: number | null; agent: string | null; reachable: boolean | null };
type Device = {
    id: number;
    name: string;
    enabled: boolean;
    sip_username: string;
    account: { id: number; name: string; code: string } | null;
    connected: boolean | null;
    registrations: Registration[];
};

const props = defineProps<{ devices: Device[]; available: boolean; problem: 'stale' | 'freeswitch' | null; checkedAt: string | null }>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'PBX/Devices', href: endpointsIndex() }, { title: 'Device status', href: index() }] },
});

// Registrations change on their own: check again every 15 seconds.
usePoll(15000, { only: ['devices', 'available', 'problem', 'checkedAt'] });

const q = ref('');
const show = ref<'' | 'connected' | 'not'>('');
const shown = computed(() => {
    const words = q.value.toLowerCase().split(/\s+/).filter(Boolean);
    return props.devices.filter((d) => {
        if (show.value === 'connected' && d.connected !== true) return false;
        if (show.value === 'not' && d.connected !== false) return false;
        const text = `${d.name} ${d.sip_username} ${d.account?.name ?? ''} ${d.account?.code ?? ''}`.toLowerCase();
        return words.every((w) => text.includes(w));
    });
});
const connected = computed(() => props.devices.filter((d) => d.connected === true).length);
const address = (r: Registration) => (r.ip ? (r.ip.includes(':') ? `[${r.ip}]` : r.ip) + (r.port ? `:${r.port}` : '') : null);
</script>

<template>
    <Head title="Device status" />

    <div class="ss-stack-4">
        <Heading
            title="Device status"
            description="Devices that reach the switch over a SIP trunk (username & password). Connected means the PBX is registered right now, so calls can be sent to it. Checked every 15 seconds."
        />

        <div v-if="problem === 'freeswitch'" class="alert alert-warning mb-0">FreeSWITCH didn't answer when asked for registrations (is it running?), so no status is shown.</div>
        <div v-else-if="problem === 'stale'" class="alert alert-warning mb-0">
            No recent reading of the registrations: they're read every 15 seconds by the scheduler (<span class="font-monospace">softswitch-scheduler</span> service). Is it running?
        </div>

        <div class="d-flex flex-wrap align-items-center gap-2">
            <select v-model="show" :class="selectClass" class="w-auto" aria-label="Show">
                <option value="">All devices</option>
                <option value="connected">Connected</option>
                <option value="not">Not connected</option>
            </select>
            <Input v-model="q" type="search" placeholder="Search name, username or customer" aria-label="Search devices" class="ss-maxw-xs" />
            <span v-if="available && checkedAt && devices.length" class="small text-secondary ms-sm-auto">
                {{ connected }} of {{ devices.length }} connected · checked {{ dateTime(checkedAt) }}
            </span>
        </div>

        <div class="card table-responsive">
            <table class="table table-vcenter card-table">
                <thead>
                    <tr>
                        <th>Status</th>
                        <th>Device</th>
                        <th>Customer</th>
                        <th>SIP username</th>
                        <th>Registered from</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="d in shown" :key="d.id">
                        <td class="text-nowrap">
                            <Badge v-if="d.connected === true" variant="success">Connected</Badge>
                            <Badge v-else-if="d.connected === false" variant="destructive">Not connected</Badge>
                            <Badge v-else variant="secondary">Unknown</Badge>
                        </td>
                        <td>
                            <Link :href="edit(d.id)" class="fw-medium">{{ d.name }}</Link>
                            <Badge v-if="!d.enabled" variant="secondary" class="ms-1">Disabled</Badge>
                        </td>
                        <td>
                            <Link v-if="d.account" :href="showAccount(d.account.id)">{{ d.account.name }}</Link>
                        </td>
                        <td class="font-monospace">{{ d.sip_username }}</td>
                        <td class="small">
                            <div v-for="(r, i) in d.registrations" :key="i">
                                <span class="font-monospace">{{ address(r) ?? '—' }}</span>
                                <span v-if="r.transport" class="text-secondary"> {{ r.transport }}</span>
                                <span v-if="r.reachable === false" class="text-danger"> · not answering pings</span>
                                <span v-if="r.agent" class="d-block text-secondary">{{ r.agent }}</span>
                            </div>
                            <span v-if="!d.registrations.length" class="text-secondary">—</span>
                        </td>
                    </tr>
                    <tr v-if="shown.length === 0">
                        <td colspan="5" class="text-center text-secondary">
                            <template v-if="devices.length">No devices match.</template>
                            <template v-else>
                                No device uses a SIP trunk yet. Set one up under <Link :href="endpointsIndex()">PBX/Devices</Link>: a device, sending calls, reached by SIP trunk.
                            </template>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>
