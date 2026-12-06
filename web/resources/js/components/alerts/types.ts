/** Settings → Alert channels. */
export type ChannelType = 'slack' | 'teams' | 'webhook';

export type Channel = {
    id: number;
    name: string;
    type: ChannelType;
    enabled: boolean;
    min_severity: 'warning' | 'critical';
    notify_resolved: boolean;
    url_hint: string;
    secret: string | null;
    status: { ok?: boolean; message?: string; checking?: boolean; at: string } | null;
};
