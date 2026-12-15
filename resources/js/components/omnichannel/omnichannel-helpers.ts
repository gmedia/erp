import type { BadgeVariant } from '@/components/ui/badge';

export type OmnichannelChannelType = 'whatsapp' | 'email';

export type OmnichannelConversationStatus = 'open' | 'pending' | 'closed';

export type OmnichannelChannel = {
    id: number;
    ulid: string;
    company_id: number | null;
    branch_id: number | null;
    name: string;
    channel_type: OmnichannelChannelType;
    config: Record<string, unknown> | null;
    has_credentials: boolean;
    is_active: boolean;
    company: { id: number; name: string } | null;
    branch: { id: number; name: string } | null;
    created_at: string | null;
    updated_at: string | null;
};

export type OmnichannelConversation = {
    id: number;
    ulid: string;
    company_id: number | null;
    branch_id: number | null;
    omnichannel_channel_id: number;
    contact_name: string | null;
    contact_handle: string;
    crm_lead_id: number | null;
    crm_opportunity_id: number | null;
    customer_id: number | null;
    assigned_user_id: number | null;
    status: OmnichannelConversationStatus;
    unread_count: number;
    last_message_at: string | null;
    channel: {
        id: number;
        ulid: string;
        name: string;
        channel_type: OmnichannelChannelType;
    } | null;
    assignee: { id: number; name: string } | null;
    lead: {
        id: number;
        ulid: string;
        lead_number: string | null;
        company_name: string;
    } | null;
    opportunity: {
        id: number;
        ulid: string;
        opportunity_number: string | null;
        title: string;
    } | null;
    customer: { id: number; name: string } | null;
    company: { id: number; name: string } | null;
    branch: { id: number; name: string } | null;
    messages_count: number;
    created_at: string | null;
    updated_at: string | null;
};

export type OmnichannelMessage = {
    id: number;
    ulid: string;
    omnichannel_conversation_id: number;
    direction: 'inbound' | 'outbound';
    sender_name: string | null;
    sender_handle: string | null;
    body: string;
    attachments: unknown[] | null;
    external_message_id: string | null;
    metadata: Record<string, unknown> | null;
    pii_redacted: boolean;
    sent_at: string | null;
    created_at: string | null;
    updated_at: string | null;
};

export type OmnichannelPaginatedResponse<T> = {
    data: T[];
    meta: {
        current_page: number;
        per_page: number;
        total: number;
        last_page: number;
        from?: number;
        to?: number;
    };
};

export const OMNICHANNEL_STATUSES: readonly OmnichannelConversationStatus[] = [
    'open',
    'pending',
    'closed',
];

export const OMNICHANNEL_CHANNEL_TYPES: readonly OmnichannelChannelType[] = [
    'whatsapp',
    'email',
];

export const OMNICHANNEL_EMAIL_PROVIDERS = ['smtp', 'imap'] as const;

export function omnichannelStatusVariant(
    status: string | null | undefined,
): BadgeVariant {
    switch (status) {
        case 'open':
            return 'info';
        case 'pending':
            return 'warning';
        case 'closed':
            return 'secondary';
        default:
            return 'outline';
    }
}

export function omnichannelStatusKey(
    status: OmnichannelConversationStatus | string,
): string {
    return `page.omnichannel_inbox.status_${status}`;
}

export function omnichannelChannelTypeKey(channelType: string): string {
    return `page.omnichannel_channels.type_${channelType}`;
}

export function conversationDisplayName(
    conversation: OmnichannelConversation,
): string {
    return conversation.contact_name?.trim() || conversation.contact_handle;
}

export function configString(
    config: Record<string, unknown> | null | undefined,
    key: string,
): string {
    const value = config?.[key];

    return typeof value === 'string' ? value : '';
}
