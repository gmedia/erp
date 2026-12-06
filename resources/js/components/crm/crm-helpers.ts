import type { BadgeVariant } from '@/components/ui/badge';
import { statusBadgeVariant } from '@/lib/status-badge';
import { formatCurrency, formatDateTime } from '@/utils/formatters';

export type CrmBranchRef = { id: number; name: string } | null;
export type CrmNamedRef = { id: number; name: string } | null;

export type CrmNamedOption = { id: number; name: string };

export const namedOptionLabel = (item: CrmNamedOption) => item.name;
export const namedOptionValue = (item: CrmNamedOption) => String(item.id);

export type CrmLead = {
    id: number;
    ulid: string;
    lead_number: string | null;
    source: string;
    company_name: string;
    contact_name: string;
    email: string | null;
    phone: string | null;
    address: string | null;
    estimated_value: string;
    currency: string;
    status: string;
    notes: string | null;
    converted_at: string | null;
    branch: CrmBranchRef;
    company: CrmNamedRef;
    owner: CrmNamedRef;
    creator: CrmNamedRef;
    converted_customer: CrmNamedRef;
    converted_opportunity: {
        id: number;
        ulid: string;
        opportunity_number: string | null;
    } | null;
    created_at: string | null;
    updated_at: string | null;
};

export type CrmOpportunityStage =
    | 'qualification'
    | 'needs_analysis'
    | 'proposal'
    | 'negotiation'
    | 'won'
    | 'lost';

export type CrmOpportunity = {
    id: number;
    ulid: string;
    opportunity_number: string | null;
    branch_id: number;
    branch: CrmBranchRef;
    crm_lead_id: number | null;
    lead: {
        id: number;
        ulid: string;
        lead_number: string | null;
        company_name: string;
    } | null;
    customer_id: number | null;
    customer: CrmNamedRef;
    owner_id: number | null;
    owner: CrmNamedRef;
    title: string;
    stage: CrmOpportunityStage;
    probability: number;
    expected_amount: string;
    currency: string;
    expected_close_date: string | null;
    closed_at: string | null;
    lost_reason: string | null;
    status: 'open' | 'won' | 'lost';
    sales_quotation_id: number | null;
    sales_quotation: {
        id: number;
        ulid: string;
        quotation_number: string | null;
        status: string;
    } | null;
    notes: string | null;
    activities_count: number;
    available_stages: CrmOpportunityStage[];
    created_at: string | null;
    updated_at: string | null;
};

export type CrmActivity = {
    id: number;
    ulid: string;
    activity_type: 'call' | 'meeting' | 'email' | 'task';
    title: string;
    description: string | null;
    status: 'planned' | 'completed' | 'cancelled';
    scheduled_at: string | null;
    completed_at: string | null;
    subject: { type: 'lead' | 'opportunity'; id: number; ulid: string | null };
    branch: CrmBranchRef;
    assignee: CrmNamedRef;
    creator: CrmNamedRef;
    created_at: string | null;
    updated_at: string | null;
};

export type CrmSubjectType = 'lead' | 'opportunity';

export const CRM_LEAD_SOURCES = [
    'referral',
    'website',
    'exhibition',
    'cold_call',
    'other',
] as const;

export const CRM_LEAD_STATUSES = [
    'new',
    'contacted',
    'qualified',
    'disqualified',
    'converted',
] as const;

export const CRM_OPPORTUNITY_STAGES: readonly CrmOpportunityStage[] = [
    'qualification',
    'needs_analysis',
    'proposal',
    'negotiation',
    'won',
    'lost',
];

export const CRM_ACTIVITY_TYPES = ['call', 'meeting', 'email', 'task'] as const;

export const CRM_ACTIVITY_STATUSES = [
    'planned',
    'completed',
    'cancelled',
] as const;

/** Kunci terjemahan `page.crm_*` untuk label enum; fallback bahasa Inggris. */
export function crmEnumLabel(
    group:
        | 'lead_source'
        | 'lead_status'
        | 'stage'
        | 'opportunity_status'
        | 'activity_type'
        | 'activity_status',
    value: string | null | undefined,
): { key: string; fallback: string } {
    const raw = value ?? '';
    return {
        key: `page.crm_common.${group}_${raw}`,
        fallback: raw
            ? raw.replace(/_/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase())
            : '-',
    };
}

/** Varian badge untuk status/tahap CRM. Memakai token semantik, tanpa warna mentah. */
export function crmStatusVariant(
    status: string | null | undefined,
): BadgeVariant {
    switch (status) {
        case 'won':
        case 'converted':
            return 'success';
        case 'lost':
        case 'disqualified':
            return 'destructive-soft';
        case 'qualified':
        case 'negotiation':
            return 'info';
        case 'contacted':
        case 'proposal':
        case 'needs_analysis':
            return 'warning';
        default:
            return statusBadgeVariant(status);
    }
}

/** Nilai nominal CRM (string desimal dari API) diformat sesuai Setting mata uang. */
export function formatCrmAmount(
    value: string | number | null | undefined,
    currency?: string | null,
): string {
    return formatCurrency(value, {
        currency: currency || undefined,
        maximumFractionDigits: 2,
    });
}

export function formatCrmDateTime(value: string | null | undefined): string {
    return value ? formatDateTime(value) : '-';
}

/** Persentase tingkat menang: menang / (menang + kalah), 0 bila belum ada yang ditutup. */
export function crmWinRate(won: number, lost: number): number {
    const closed = won + lost;

    return closed === 0 ? 0 : Math.round((won / closed) * 1000) / 10;
}
