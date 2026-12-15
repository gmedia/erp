import type { BadgeVariant } from '@/components/ui/badge';

export const FIELD_SALES_VISIT_STATUSES = [
    'planned',
    'checked_in',
    'completed',
    'cancelled',
] as const;

export type FieldSalesVisitStatus = (typeof FIELD_SALES_VISIT_STATUSES)[number];

export type FieldSalesVisitPhoto = {
    id: number;
    ulid: string;
    path: string;
    original_name: string | null;
    mime_type: string | null;
    size_bytes: number | null;
    taken_at: string | null;
    created_at: string | null;
    lat?: string | null;
    lng?: string | null;
};

export type FieldSalesVisitNamedRef = { id: number; name: string } | null;

export type FieldSalesVisitCustomerRef = {
    id: number;
    ulid: string;
    name: string;
} | null;

export type FieldSalesVisitLeadRef = {
    id: number;
    ulid: string;
    lead_number: string | null;
} | null;

export type FieldSalesVisit = {
    id: number;
    ulid: string;
    company_id: number | null;
    company: FieldSalesVisitNamedRef;
    branch_id: number;
    branch: FieldSalesVisitNamedRef;
    sales_user_id: number;
    sales_user: FieldSalesVisitNamedRef;
    customer_id: number | null;
    customer: FieldSalesVisitCustomerRef;
    crm_lead_id: number | null;
    crm_lead: FieldSalesVisitLeadRef;
    check_in_at: string;
    check_out_at: string | null;
    status: FieldSalesVisitStatus;
    purpose: string | null;
    notes: string | null;
    consent_given_at: string | null;
    retention_until: string | null;
    photos: FieldSalesVisitPhoto[];
    created_at: string | null;
    updated_at: string | null;
    check_in_lat?: string | null;
    check_in_lng?: string | null;
    check_in_accuracy_m?: string | null;
    check_out_lat?: string | null;
    check_out_lng?: string | null;
};

export type FieldSalesVisitListResponse = {
    data: FieldSalesVisit[];
    meta: {
        current_page: number;
        per_page: number;
        total: number;
        last_page: number;
        from?: number;
        to?: number;
    };
};

export type FieldSalesVisitDetailResponse = { data: FieldSalesVisit };

export const FIELD_SALES_VISITS_QUERY_KEY = 'field-sales-visits';
export const FIELD_SALES_VISIT_QUERY_KEY = 'field-sales-visit';

export function fieldSalesVisitQueryKey(ulid: string) {
    return [FIELD_SALES_VISIT_QUERY_KEY, ulid] as const;
}

const STATUS_VARIANTS: Record<string, BadgeVariant> = {
    planned: 'neutral',
    checked_in: 'info',
    completed: 'success',
    cancelled: 'destructive-soft',
};

export function fieldSalesStatusVariant(
    status: string | null | undefined,
): BadgeVariant {
    if (!status) {
        return 'neutral';
    }

    return STATUS_VARIANTS[status] ?? 'neutral';
}

export function fieldSalesStatusLabelKey(
    status: string | null | undefined,
): string {
    return `field_sales.page.status.${status ?? 'unknown'}`;
}

export function fieldSalesVisitParty(visit: FieldSalesVisit): string | null {
    return visit.customer?.name ?? visit.crm_lead?.lead_number ?? null;
}

export function fieldSalesVisitTitle(visit: FieldSalesVisit): string {
    if (visit.purpose) {
        return visit.purpose;
    }

    return visit.ulid.slice(-8);
}

export function formatCoordinates(
    lat: string | null | undefined,
    lng: string | null | undefined,
): string {
    if (!lat || !lng) {
        return '-';
    }

    return `${lat}, ${lng}`;
}

export function formatPhotoSize(sizeBytes: number | null | undefined): string {
    if (sizeBytes === null || sizeBytes === undefined) {
        return '-';
    }

    if (sizeBytes < 1024) {
        return `${sizeBytes} B`;
    }

    const kb = sizeBytes / 1024;

    if (kb < 1024) {
        return `${kb.toFixed(1)} KB`;
    }

    return `${(kb / 1024).toFixed(1)} MB`;
}

export type FieldSalesVisitCheckInPayload = {
    customer_id?: number;
    crm_lead_id?: number;
    purpose?: string | null;
    notes?: string | null;
    check_in_lat: number;
    check_in_lng: number;
    check_in_accuracy_m?: number;
    consent_given: true;
};

export type FieldSalesVisitCheckOutPayload = {
    status: 'completed';
    check_out_lat: number;
    check_out_lng: number;
    notes?: string | null;
};
