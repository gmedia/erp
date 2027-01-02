export const RECURRING_DOCUMENT_ENDPOINT = '/api/recurring-documents';
export const RECURRING_DOCUMENT_QUERY_KEY = ['recurring-documents'] as const;

export const RECURRING_DOCUMENT_STATUSES = [
    'active',
    'paused',
    'completed',
    'cancelled',
] as const;

export const RECURRING_DOCUMENT_TYPES = [
    'customer_invoice',
    'supplier_bill',
] as const;

export const RECURRING_DOCUMENT_FREQUENCIES = [
    'daily',
    'weekly',
    'monthly',
    'quarterly',
    'yearly',
] as const;

export const RECURRING_DOCUMENT_MODES = ['draft', 'auto_post'] as const;

export type RecurringDocumentStatus =
    (typeof RECURRING_DOCUMENT_STATUSES)[number];
export type RecurringDocumentType = (typeof RECURRING_DOCUMENT_TYPES)[number];
export type RecurringDocumentFrequency =
    (typeof RECURRING_DOCUMENT_FREQUENCIES)[number];
export type RecurringDocumentMode = (typeof RECURRING_DOCUMENT_MODES)[number];

export interface RecurringDocumentLine {
    id: number;
    line_order: number;
    product_id: number | null;
    product: {
        id: number;
        ulid?: string;
        code?: string | null;
        name: string;
    } | null;
    account_id: number | null;
    account: {
        id: number;
        code: string;
        name: string;
    } | null;
    unit_id: number | null;
    unit: {
        id: number;
        name: string;
        symbol?: string | null;
    } | null;
    description: string;
    quantity: string;
    unit_price: string;
    discount_percent: string;
    tax_rule_id: number | null;
    tax_rule: {
        id: number;
        ulid?: string;
        code: string;
        name: string;
        rate_percent: string;
        dpp_multiplier: string;
        tax_type: string;
    } | null;
    tax_percent: string;
    notes: string | null;
}

export interface RecurringDocument {
    id: number;
    ulid: string;
    company_id: number;
    branch_id: number;
    branch: { id: number; name: string } | null;
    document_type: RecurringDocumentType;
    code: string;
    name: string;
    customer_id: number | null;
    customer: {
        id: number;
        ulid?: string;
        name: string;
    } | null;
    supplier_id: number | null;
    supplier: {
        id: number;
        ulid?: string;
        name: string;
    } | null;
    currency: string;
    exchange_rate: string | null;
    payment_term_days: number;
    frequency: RecurringDocumentFrequency;
    interval_count: number;
    start_date: string;
    end_date: string | null;
    next_run_date: string;
    last_run_at: string | null;
    max_occurrences: number | null;
    run_count: number;
    generation_mode: RecurringDocumentMode;
    status: RecurringDocumentStatus;
    notes: string | null;
    created_by: { id: number; name: string | null } | null;
    updated_by: { id: number; name: string | null } | null;
    lines: RecurringDocumentLine[];
    lines_count: number | null;
    runs_count: number | null;
    created_at: string | null;
    updated_at: string | null;
}

export interface RecurringDocumentRun {
    id: number;
    ulid: string;
    recurring_document_id: number;
    company_id: number;
    scheduled_date: string;
    status: 'generated' | 'posted' | 'failed' | 'skipped';
    customer_invoice_id: number | null;
    customer_invoice: {
        id: number;
        ulid: string;
        invoice_number: string | null;
        status: string;
    } | null;
    supplier_bill_id: number | null;
    supplier_bill: {
        id: number;
        ulid: string;
        bill_number: string | null;
        status: string;
    } | null;
    idempotency_key: string;
    error_message: string | null;
    executed_by: { id: number; name: string | null } | null;
    executed_at: string | null;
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
    return t(`recurring_documents.ui.${key}`, params);
}

export function statusLabel(t: Translate, status: string): string {
    const key = `status.${status}`;
    const translated = ui(t, key);

    return translated === `recurring_documents.ui.${key}` ? status : translated;
}

export function documentTypeLabel(t: Translate, type: string): string {
    const key = `document_type.${type}`;
    const translated = ui(t, key);

    return translated === `recurring_documents.ui.${key}` ? type : translated;
}

export function frequencyLabel(t: Translate, frequency: string): string {
    const key = `frequency.${frequency}`;
    const translated = ui(t, key);

    return translated === `recurring_documents.ui.${key}`
        ? frequency
        : translated;
}

export function modeLabel(t: Translate, mode: string): string {
    const key = `mode.${mode}`;
    const translated = ui(t, key);

    return translated === `recurring_documents.ui.${key}` ? mode : translated;
}

export function runStatusLabel(t: Translate, status: string): string {
    const key = `run_status.${status}`;
    const translated = ui(t, key);

    return translated === `recurring_documents.ui.${key}` ? status : translated;
}

export function todayInputValue(): string {
    const now = new Date();
    const month = String(now.getMonth() + 1).padStart(2, '0');
    const day = String(now.getDate()).padStart(2, '0');

    return `${now.getFullYear()}-${month}-${day}`;
}
