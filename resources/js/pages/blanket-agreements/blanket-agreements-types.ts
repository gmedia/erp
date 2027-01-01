export const BLANKET_AGREEMENT_ENDPOINT = '/api/blanket-agreements';
export const BLANKET_AGREEMENT_QUERY_KEY = ['blanket-agreements'] as const;

export const BLANKET_AGREEMENT_STATUSES = [
    'draft',
    'active',
    'exhausted',
    'expired',
    'closed',
] as const;

export type BlanketAgreementStatus =
    (typeof BLANKET_AGREEMENT_STATUSES)[number];

export interface BlanketAgreementItem {
    id: number;
    blanket_purchase_agreement_id: number;
    product_id: number;
    product: {
        id: number;
        ulid?: string;
        code?: string;
        name: string;
    } | null;
    unit_id: number;
    unit: {
        id: number;
        name: string;
        symbol?: string | null;
    } | null;
    description: string;
    agreed_unit_price: string;
    contracted_qty: string;
    released_qty: string;
    remaining_qty: string;
    notes: string | null;
}

export interface BlanketAgreementSummary {
    remaining_max_amount: string | null;
    total_contracted_qty: string | null;
    total_released_qty: string | null;
    remaining_qty: string | null;
}

export interface BlanketAgreement {
    id: number;
    ulid: string;
    company_id: number;
    branch_id: number | null;
    branch: { id: number; name: string } | null;
    supplier_id: number;
    supplier: {
        id: number;
        ulid?: string;
        name: string;
        email?: string | null;
    } | null;
    number: string;
    title: string;
    currency_code: string;
    start_date: string;
    end_date: string;
    max_amount: string | null;
    committed_amount: string;
    remaining_amount: string | null;
    status: BlanketAgreementStatus;
    terms: string | null;
    notes: string | null;
    activated_at: string | null;
    closed_at: string | null;
    close_reason: string | null;
    created_by: { id: number; name: string | null } | null;
    updated_by: { id: number; name: string | null } | null;
    items_count: number | null;
    summary: BlanketAgreementSummary;
    items?: BlanketAgreementItem[];
    created_at: string | null;
    updated_at: string | null;
}

export interface BlanketAgreementRelease {
    id: number;
    company_id: number;
    blanket_purchase_agreement_id: number;
    purchase_order_id: number;
    purchase_order_ulid: string | null;
    po_number: string | null;
    purchase_order: {
        id: number;
        ulid: string;
        po_number: string | null;
        status: string;
        grand_total: string;
    } | null;
    released_amount: string;
    released_at: string | null;
    release_date: string | null;
    released_by: { id: number; name: string | null } | null;
    notes: string | null;
    created_at: string | null;
    updated_at: string | null;
}

export interface PaginatedResponse<T> {
    data: T[];
    meta?: {
        current_page?: number;
        per_page?: number;
        total?: number;
        last_page?: number;
        from?: number;
        to?: number;
    };
}

export type Translate = (
    key: string,
    params?: Record<string, string>,
) => string;

export function ui(
    t: Translate,
    key: string,
    params?: Record<string, string>,
): string {
    return t(`blanket_agreements.ui.${key}`, params);
}

export function statusLabel(t: Translate, status: string): string {
    const key = `status.${status}`;
    const translated = ui(t, key);

    return translated === `blanket_agreements.ui.${key}` ? status : translated;
}

export function todayInputValue(): string {
    const now = new Date();
    const month = String(now.getMonth() + 1).padStart(2, '0');
    const day = String(now.getDate()).padStart(2, '0');

    return `${now.getFullYear()}-${month}-${day}`;
}

export function consumptionPercent(
    committed: string,
    maxAmount: string | null,
): number {
    if (!maxAmount) {
        return 0;
    }

    const max = Number.parseFloat(maxAmount);
    const used = Number.parseFloat(committed);

    if (!Number.isFinite(max) || max <= 0 || !Number.isFinite(used)) {
        return 0;
    }

    return Math.min(100, Math.max(0, (used / max) * 100));
}
