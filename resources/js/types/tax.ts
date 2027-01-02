import { BaseEntity } from './entity';

export type TaxCategory = 'vat' | 'withholding' | 'composite';

export type TaxType =
    'ppn_output' | 'ppn_input' | 'pph_23' | 'pph_4_2' | 'pph_22' | 'ppnbm';

export type TaxDppBasisType =
    'full_price' | 'dpp_nilai_lain' | 'custom_formula';

export interface TaxGroup extends BaseEntity {
    ulid: string;
    company_id: number | null;
    code: string;
    name: string;
    tax_category: TaxCategory;
    description: string | null;
    is_active: boolean;
}

export interface TaxGroupFormData {
    code: string;
    name: string;
    tax_category: TaxCategory;
    description: string;
    is_active: boolean;
}

export interface TaxGroupRef {
    id: number;
    ulid: string;
    code: string;
    name: string;
}

export interface AccountRef {
    id: number;
    code: string;
    name: string;
}

export interface TaxRuleSummary {
    id: number;
    code: string;
    name: string;
    rate_percent: string;
    dpp_multiplier: string;
    tax_type: string;
    is_inclusive: boolean;
    is_creditable: boolean;
}

export type PurchaseTaxRuleSummary = TaxRuleSummary;

export interface TaxRule extends BaseEntity {
    ulid: string;
    company_id: number | null;
    tax_group_id: number;
    tax_group?: TaxGroupRef | null;
    code: string;
    name: string;
    tax_type: TaxType;
    tax_object_code: string | null;
    rate_percent: string;
    dpp_basis_type: TaxDppBasisType;
    dpp_multiplier: string;
    calculation_formula: Record<string, unknown> | null;
    is_inclusive: boolean;
    is_withholding: boolean;
    is_creditable: boolean;
    account_id: number;
    account?: AccountRef | null;
    effective_from: string;
    effective_to: string | null;
    is_active: boolean;
    consultant_approved_at: string | null;
    consultant_approved_by_name: string | null;
    consultant_license_ref: string | null;
    u6_verification_notes: string | null;
}

export interface TaxRuleFormData {
    tax_group_id: string;
    code: string;
    name: string;
    tax_type: TaxType;
    tax_object_code: string;
    rate_percent: string;
    dpp_basis_type: TaxDppBasisType;
    dpp_multiplier: string;
    is_inclusive: boolean;
    is_withholding: boolean;
    is_creditable: boolean;
    account_id: string;
    effective_from: string;
    effective_to: string;
    is_active: boolean;
}

export interface ApproveTaxRuleU6FormData {
    consultant_approved_by_name: string;
    consultant_license_ref: string;
    u6_verification_notes: string;
}

export type TaxDirection = 'output' | 'input';

export type TaxInvoiceDocumentKind =
    'faktur_pajak' | 'faktur_pengganti' | 'nota_retur';

export type TaxInvoiceStatus =
    | 'draft'
    | 'ready_to_export'
    | 'exported'
    | 'reported'
    | 'replaced'
    | 'cancelled';

export interface TaxInvoice extends BaseEntity {
    ulid: string;
    branch_id: number;
    company_id: number | null;
    direction: TaxDirection;
    document_kind: TaxInvoiceDocumentKind;
    source_type: string;
    source_id: number;
    replaced_tax_invoice_id: number | null;
    tax_invoice_number: string;
    transaction_code: string | null;
    replacement_sequence: number;
    tax_date: string;
    tax_period_month: number | null;
    tax_period_year: number | null;
    counterparty_name: string;
    counterparty_npwp_16: string | null;
    counterparty_nik: string | null;
    counterparty_nitku_22: string | null;
    counterparty_address: string | null;
    currency: string;
    tax_exchange_rate: string | null;
    dpp_idr: string;
    ppn_idr: string;
    ppnbm_idr: string;
    status: TaxInvoiceStatus;
    coretax_export_batch_id: number | null;
    journal_entry_id: number | null;
    created_by: number | null;
    approved_by: number | null;
    approved_at: string | null;
}

export interface TaxInvoiceFormData {
    source_type: string;
    source_id: string;
    tax_invoice_number: string;
    transaction_code: string;
    tax_date: string;
    tax_period_month: string;
    tax_period_year: string;
    tax_exchange_rate: string;
    dpp_idr: string;
    ppn_idr: string;
    ppnbm_idr: string;
    counterparty_npwp_16: string;
    counterparty_nik: string;
    counterparty_nitku_22: string;
    counterparty_address: string;
}

export interface ReplaceTaxInvoiceFormData {
    tax_invoice_number: string;
    tax_date: string;
    dpp_idr: string;
    ppn_idr: string;
    ppnbm_idr: string;
}

export interface NotaReturFormData {
    credit_note_id: string;
    tax_invoice_number: string;
    tax_date: string;
    dpp_idr: string;
    ppn_idr: string;
    ppnbm_idr: string;
}

export interface PurchaseNotaReturFormData {
    original_tax_invoice_id: string;
    tax_invoice_number: string;
    tax_date: string;
}

/** Faktur masukan yang bisa diretur; DPP dan PPN dihitung server dari barang yang diretur. */
export interface PurchaseNotaReturOriginal {
    id: number;
    tax_invoice_number: string;
    tax_date: string;
    bill_number: string | null;
    dpp_idr: string;
    ppn_idr: string;
}

export interface SupplierReturnNotaRetur {
    note: TaxInvoice | null;
    can_create: boolean;
    originals: PurchaseNotaReturOriginal[];
}

export type WithholdingTaxDirection = 'receivable_credit' | 'payable_withheld';

export type WithholdingTaxSlipStatus =
    'draft' | 'issued' | 'allocated' | 'exported' | 'void';

export interface WithholdingTaxSlip extends BaseEntity {
    ulid: string;
    branch_id: number;
    company_id: number | null;
    direction: WithholdingTaxDirection;
    slip_number: string;
    slip_date: string;
    tax_period_month: number | null;
    tax_period_year: number | null;
    tax_rule_id: number;
    tax_rule?: { id: number; ulid: string; code: string; name: string } | null;
    branch?: { id: number; name: string } | null;
    account_id: number | null;
    customer_invoice_id: number | null;
    supplier_bill_id: number | null;
    ar_receipt_id: number | null;
    ap_payment_id: number | null;
    counterparty_name: string;
    counterparty_npwp_16: string | null;
    counterparty_nik: string | null;
    counterparty_nitku_22: string | null;
    dpp_amount: string;
    rate_percent_snapshot: string | null;
    withholding_amount: string;
    currency: string;
    tax_exchange_rate: string | null;
    withholding_amount_idr: string;
    status: WithholdingTaxSlipStatus;
    coretax_export_batch_id: number | null;
    created_by: number | null;
}

export interface WithholdingTaxSlipFormData {
    direction: WithholdingTaxDirection;
    slip_number: string;
    slip_date: string;
    tax_period_month: string;
    tax_period_year: string;
    tax_rule_id: string;
    branch_id: string;
    customer_invoice_id: string;
    supplier_bill_id: string;
    dpp_amount: string;
    rate_percent_snapshot: string;
    counterparty_name: string;
    counterparty_npwp_16: string;
    counterparty_nik: string;
    counterparty_nitku_22: string;
}

/** Harus identik dengan `CoretaxExportTemplate::EXPORT_TYPES` (backend). */
export const CORETAX_EXPORT_TYPES = [
    'vat_output_xml',
    'vat_input_csv',
    'nota_retur_xml',
    'vat_digunggung_xml',
    'vat_digunggung_csv',
    'withholding_bupot_xml',
    'withholding_bupot_csv',
    'bupot_21_bulanan_xml',
    'bupot_21_bulanan_csv',
    'bupot_21_a1_xml',
] as const;

export type CoretaxExportType = (typeof CORETAX_EXPORT_TYPES)[number];

export type CoretaxExportBatchStatus =
    'queued' | 'processing' | 'completed' | 'failed';

export interface CoretaxExportBatch extends BaseEntity {
    ulid: string;
    branch_id: number;
    company_id: number | null;
    batch_number: string;
    export_type: CoretaxExportType;
    coretax_export_template_id: number | null;
    schema_version: string | null;
    tax_period_month: number;
    tax_period_year: number;
    is_simulation: boolean;
    record_count: number | null;
    total_dpp_idr: string | null;
    total_tax_idr: string | null;
    status: CoretaxExportBatchStatus;
    has_file: boolean;
    checksum_sha256: string | null;
    consultant_signoff_ref: string | null;
    error_message: string | null;
    requested_by: number | null;
    completed_at: string | null;
}

export interface CoretaxExportBatchFormData {
    branch_id: string;
    export_type: CoretaxExportType | '';
    coretax_export_template_id: string;
    tax_period_month: string;
    tax_period_year: string;
    is_simulation: boolean;
}

export interface CoretaxXmlValidationError {
    line: number;
    code: number;
    message: string;
}

export interface CoretaxXmlValidationResult {
    valid: boolean;
    applicable: boolean;
    schema: string | null;
    error_count: number;
    errors: CoretaxXmlValidationError[];
}

export interface CoretaxExportTemplate extends BaseEntity {
    ulid: string;
    company_id: number | null;
    code: string;
    name: string;
    export_type: CoretaxExportType;
    schema_version: string;
    xml_namespace: string | null;
    is_active: boolean;
    consultant_approved_at: string | null;
    consultant_approved_by_name: string | null;
    consultant_license_ref: string | null;
    u6_verification_notes: string | null;
    is_u6_approved: boolean;
}

export interface TaxReconciliationCountByStatus {
    [status: string]: number;
}

export interface TaxReconciliationVatSide {
    dpp: string;
    ppn: string;
    ppnbm: string;
    count_by_status: TaxReconciliationCountByStatus;
}

export interface TaxReconciliationWithholdingRow {
    direction: WithholdingTaxDirection;
    tax_type: string;
    slip_count: number;
    total_dpp_amount: string;
    total_withholding_idr: string;
}

export interface TaxReconciliationReport {
    period: { tax_period_year: number; tax_period_month: number };
    branch_id: number | null;
    vat_output: TaxReconciliationVatSide;
    vat_input: TaxReconciliationVatSide;
    vat_summary: {
        net_ppn_payable_idr: string;
        position: 'kurang_bayar' | 'lebih_bayar' | 'nihil';
    };
    withholding_summary: TaxReconciliationWithholdingRow[];
    gl_reconciliation: {
        variance_ppn_output_idr: string;
        variance_ppn_input_idr: string;
    };
}
