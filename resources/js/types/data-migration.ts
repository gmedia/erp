/**
 * Tipe untuk Guided Cutover & Migration Wizard (T7A-PR5, #1606).
 * Mengikuti kontrak API `routes/api/data-migration.php`; URL publik batch memakai `ulid`.
 */

export type MigrationSourceSystem =
    'accurate' | 'jurnal' | 'odoo' | 'excel_standard';

export type MigrationEntityType =
    | 'customers'
    | 'suppliers'
    | 'products'
    | 'gl_opening_balances'
    | 'open_ar_invoices'
    | 'open_ap_bills'
    | 'opening_inventory'
    | 'fixed_assets';

export type MigrationBatchStatus =
    | 'draft'
    | 'uploaded'
    | 'staged'
    | 'validated'
    | 'dry_run_failed'
    | 'committing'
    | 'committed'
    | 'rolled_back'
    | 'failed';

export type MigrationRowStatus =
    'pending' | 'valid' | 'invalid' | 'committed' | 'rolled_back';

export interface PaginationMeta {
    current_page: number;
    per_page: number;
    total: number;
    last_page: number;
    from: number | null;
    to: number | null;
}

export interface PaginatedResponse<T> {
    data: T[];
    meta: PaginationMeta;
}

export interface MigrationPresetField {
    field: string;
    type: string;
    required: boolean;
    label: string;
}

export interface MigrationSourceSystemOption {
    key: MigrationSourceSystem;
    label: string;
    description: string;
    entity_types: MigrationEntityType[];
}

export interface MigrationEntityOption {
    key: MigrationEntityType;
    label: string;
    fields: MigrationPresetField[];
    required_fields: string[];
    template_headers: Record<string, string[]>;
}

export interface MigrationPresetCatalog {
    source_systems: MigrationSourceSystemOption[];
    entity_types: MigrationEntityOption[];
}

export interface MigrationBranchReference {
    id: number;
    ulid: string;
    name: string;
}

export interface MigrationWarehouseReference {
    id: number;
    ulid: string;
    code: string | null;
    name: string;
    branch_id: number | null;
}

export interface MigrationReferencesResponse {
    branches: MigrationBranchReference[];
    warehouses: MigrationWarehouseReference[];
}

export interface MigrationAutoMap {
    mapping: Record<string, string>;
    unmapped_headers: string[];
    missing_required_fields: string[];
}

export interface MigrationBatchCommitMetadata {
    group_ulid?: string;
    job_batch_id?: string;
    cutover_date?: string;
    started_at?: string;
    completed_at?: string;
    batch_ulids?: string[];
    clearing_39900_net_by_branch?: Record<string, string>;
}

export interface MigrationBatchMetadata {
    auto_map?: MigrationAutoMap;
    commit?: MigrationBatchCommitMetadata;
    commit_failure?: { message?: string; at?: string; compensated?: boolean };
    rollback?: { at?: string };
    [key: string]: unknown;
}

export interface MigrationBatch {
    id: number;
    ulid: string;
    company_id: number;
    name: string | null;
    status: MigrationBatchStatus;
    source_system: MigrationSourceSystem | null;
    entity_type: MigrationEntityType | null;
    source_filename: string | null;
    detected_headers: string[];
    column_mapping: Record<string, string>;
    auto_map: MigrationAutoMap | null;
    total_rows: number;
    valid_rows: number;
    invalid_rows: number;
    staging_rows_count: number | null;
    committed_at: string | null;
    rolled_back_at: string | null;
    dry_run_report: CutoverDryRunReport | null;
    dry_run_at: string | null;
    metadata: MigrationBatchMetadata;
    company?: { id: number; name: string } | null;
    creator?: { id: number; name: string } | null;
    created_at: string | null;
    updated_at: string | null;
}

export interface MigrationStagingRow {
    id: number;
    ulid: string;
    migration_batch_id: number;
    row_number: number;
    entity_type: MigrationEntityType | null;
    status: MigrationRowStatus;
    is_valid: boolean;
    payload: Record<string, unknown>;
    normalized_payload: Record<string, unknown>;
    /** Objek `{field: pesan[]}`; array kosong bila baris valid. */
    errors: Record<string, string[]> | never[];
}

export interface CutoverClearingBranchSummary {
    branch_id: number;
    branch_code: string;
    branch_name: string;
    gl_diverted_debit: string;
    gl_diverted_credit: string;
    subledger_ar_credit: string;
    subledger_ap_debit: string;
    subledger_inventory_credit: string;
    subledger_assets_credit: string;
    net_39900_balance: string;
    is_zero: boolean;
}

export interface CutoverBranchTieOut {
    branch_id: number;
    branch_code: string;
    branch_name: string;
    gl_ar_vs_open_ar_variance: string;
    gl_ap_vs_open_ap_variance: string;
    gl_inventory_vs_stock_variance: string;
    gl_fixed_asset_nbv_vs_register_variance: string;
}

export interface CutoverBlockingReason {
    code: string;
    message: string;
    [key: string]: unknown;
}

export interface CutoverPeriodCheck {
    cutover_date: string;
    required: boolean;
    fiscal_year_name: string | null;
    fiscal_year_open: boolean;
    period_locked: boolean;
    ok: boolean;
    code: string | null;
}

export interface CutoverBatchPreview {
    batch_id: number;
    batch_ulid: string;
    name: string | null;
    entity_type: MigrationEntityType;
    status_after: MigrationBatchStatus;
    row_count: number;
    valid_rows: number;
    error_rows: number;
}

export interface CutoverSimulatedLine {
    account_code: string;
    branch_id: number;
    debit: string;
    credit: string;
}

export interface CutoverSimulatedJournal {
    source_batch_ulid: string;
    entity_type: MigrationEntityType;
    reference: string;
    entry_date: string;
    lines: CutoverSimulatedLine[];
}

export interface CutoverDryRunReport {
    cutover_date: string;
    dry_run_at: string;
    clearing_account: { id: number; code: string; name: string } | null;
    batches: CutoverBatchPreview[];
    total_debit: string;
    total_credit: string;
    is_balanced: boolean;
    clearing_39900_summary: CutoverClearingBranchSummary[];
    branch_tie_out: CutoverBranchTieOut[];
    period_check: CutoverPeriodCheck;
    error_rows: number;
    blocking_reasons: CutoverBlockingReason[];
    commit_ready: boolean;
    simulated_journal_entries: CutoverSimulatedJournal[];
}

export interface CutoverCommitResult {
    group_ulid: string;
    job_batch_id: string | null;
    cutover_date: string;
    status: 'committed' | 'committing';
    completed: boolean;
    batches: MigrationBatch[];
    clearing_39900_summary: CutoverClearingBranchSummary[];
}

export interface CutoverReversalJournal {
    id: number;
    ulid: string;
    entry_number: string;
    reference: string | null;
    entry_date: string;
}

export interface CutoverRollbackResult {
    status: 'rolled_back';
    batches: MigrationBatch[];
    reversal_journals: CutoverReversalJournal[];
    clearing_39900_net_by_branch: Record<string, string>;
}

/** Rincian penolakan 422 dari gerbang commit/rollback (`CutoverRejectedException`). */
export interface CutoverRejection {
    message: string;
    errorCode: string | null;
    reasons: CutoverBlockingReason[];
    nonZeroBranches: Array<{
        branch_name: string | null;
        net_39900_balance: string | null;
    }>;
}
