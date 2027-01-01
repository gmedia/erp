export const AUTO_DOC_RULES_ENDPOINT = '/api/intercompany-auto-doc-rules';
export const AUTO_DOC_LINKS_ENDPOINT = '/api/intercompany-auto-doc-links';
export const AUTO_DOC_RULES_QUERY_KEY = [
    'intercompany-auto-doc-rules',
] as const;
export const AUTO_DOC_LINKS_QUERY_KEY = [
    'intercompany-auto-doc-links',
] as const;

export const AUTO_DOC_SOURCE_TYPES = [
    'purchase_order',
    'customer_invoice',
] as const;
export const AUTO_DOC_TARGET_TYPES = ['sales_order', 'supplier_bill'] as const;

export type AutoDocSourceType = (typeof AUTO_DOC_SOURCE_TYPES)[number];
export type AutoDocTargetType = (typeof AUTO_DOC_TARGET_TYPES)[number];

export interface CompanyRef {
    id: number;
    ulid: string;
    code: string;
    name: string;
}

export interface PartyRef {
    id: number;
    ulid: string;
    name: string;
}

export interface SimpleRef {
    id: number;
    name: string;
}

export interface AutoDocRule {
    id: number;
    ulid: string;
    buyer_company_id: number;
    seller_company_id: number;
    buyer_company: CompanyRef | null;
    seller_company: CompanyRef | null;
    buyer_branch_id: number | null;
    seller_branch_id: number | null;
    buyer_branch: SimpleRef | null;
    seller_branch: SimpleRef | null;
    buyer_supplier_id: number;
    seller_customer_id: number;
    buyer_supplier: PartyRef | null;
    seller_customer: PartyRef | null;
    buyer_warehouse_id: number | null;
    seller_warehouse_id: number | null;
    buyer_warehouse: PartyRef | null;
    seller_warehouse: PartyRef | null;
    is_enabled: boolean;
    auto_generate_so_from_po: boolean;
    auto_generate_bill_from_invoice: boolean;
    notes: string | null;
    created_by: number | null;
    updated_by: number | null;
    created_at: string | null;
    updated_at: string | null;
}

export interface AutoDocLink {
    id: number;
    ulid: string;
    rule_id: number;
    rule_ulid: string | null;
    source_type: string;
    source_id: number;
    source_ulid: string | null;
    source_number: string | null;
    source_company_id: number;
    source_company: CompanyRef | null;
    target_type: string;
    target_id: number;
    target_ulid: string | null;
    target_number: string | null;
    target_company_id: number;
    target_company: CompanyRef | null;
    generated_by: number | null;
    generated_at: string | null;
    created_at: string | null;
}

const DOCUMENT_BASE_PATHS: Record<string, string> = {
    purchase_order: '/purchase-orders',
    customer_invoice: '/customer-invoices',
    sales_order: '/sales-orders',
    supplier_bill: '/supplier-bills',
};

/** Tautan daftar dokumen memakai ULID publik (bukan id internal) sebagai identitas dokumen. */
export function documentListHref(
    type: string,
    ulid: string,
    number: string | null,
): string {
    const base = DOCUMENT_BASE_PATHS[type] ?? '/';
    const search = encodeURIComponent(number ?? ulid);

    return `${base}?search=${search}&document_ulid=${encodeURIComponent(ulid)}`;
}

export function serverErrorMessage(error: unknown, fallback: string): string {
    const response = (error as { response?: { data?: { message?: string } } })
        ?.response;

    return response?.data?.message ?? fallback;
}
