export const CONSOLIDATION_METHODS = ['full', 'equity', 'none'] as const;

export type ConsolidationMethod = (typeof CONSOLIDATION_METHODS)[number];

export const BUDGET_CONTROL_MODES = ['off', 'warn', 'block'] as const;

export type BudgetControlMode = (typeof BUDGET_CONTROL_MODES)[number];

export interface CompanyRef {
    id: number;
    ulid?: string;
    code: string;
    name: string;
}

/** Bentuk `CompanyResource` backend (T4D-PR1). Desimal tetap string. */
export interface Company {
    id: number;
    ulid: string;
    code: string;
    name: string;
    legal_name: string | null;
    tax_id: string | null;
    is_pkp: boolean;
    base_currency_id: number | null;
    base_currency?: CompanyRef | null;
    parent_company_id: number | null;
    parent_company?: CompanyRef | null;
    ownership_percentage: string;
    consolidation_method: ConsolidationMethod;
    acquisition_date: string | null;
    acquisition_exchange_rate: string | null;
    logo_path: string | null;
    logo_url: string | null;
    address: string | null;
    phone: string | null;
    email: string | null;
    website: string | null;
    pdf_signer_name: string | null;
    pdf_signer_title: string | null;
    /** Gambarnya sendiri tidak dikirim server, hanya ada atau tidaknya. */
    has_pdf_signature: boolean;
    is_default: boolean;
    is_active: boolean;
    portal_enabled: boolean;
    budget_control_mode: BudgetControlMode;
    sales_backorder_enabled: boolean | null;
    branches_count?: number;
    subsidiaries_count?: number;
    created_at: string | null;
    updated_at: string | null;
}

/** Payload `StoreCompanyRequest` / `UpdateCompanyRequest`. */
export interface CompanyPayload {
    code: string;
    name: string;
    legal_name: string | null;
    tax_id: string | null;
    is_pkp: boolean;
    base_currency_id: number | null;
    parent_company_id: number | null;
    ownership_percentage: string;
    consolidation_method: ConsolidationMethod;
    acquisition_date: string | null;
    acquisition_exchange_rate: string | null;
    is_active: boolean;
    portal_enabled: boolean;
    budget_control_mode: BudgetControlMode;
    sales_backorder_enabled: boolean | null;
    logo_upload_id?: string;
    address: string | null;
    phone: string | null;
    email: string | null;
    website: string | null;
    pdf_signer_name: string | null;
    pdf_signer_title: string | null;
    pdf_signature_upload_id?: string;
    clear_pdf_signature?: boolean;
}
