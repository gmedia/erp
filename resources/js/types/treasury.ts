import { type ChunkedUploadResult } from '@/hooks/useChunkedUpload';

export interface TreasuryAccountRef {
    id: number;
    code: string;
    name: string;
}

export interface ExpenseCategory {
    id: number;
    ulid: string;
    code: string;
    name: string;
    requires_receipt: boolean;
    max_amount_per_claim: string | null;
    is_active: boolean;
    default_account: TreasuryAccountRef | null;
    created_at: string | null;
    updated_at: string | null;
}

export interface ExpenseCategoryFormData {
    code: string;
    name: string;
    default_account_id: string;
    requires_receipt: boolean;
    max_amount_per_claim: string;
    is_active: boolean;
}

export interface PettyCashFund {
    id: number;
    ulid: string;
    code: string;
    name: string;
    currency: string;
    imprest_limit: string;
    current_balance: string;
    is_active: boolean;
    branch: { id: number; name: string } | null;
    gl_account: TreasuryAccountRef | null;
    custodian: { id: number; name: string } | null;
    created_at: string | null;
    updated_at: string | null;
}

export interface PettyCashFundFormData {
    code: string;
    name: string;
    branch_id: string;
    gl_account_id: string;
    custodian_employee_id: string;
    imprest_limit: string;
    is_active: boolean;
}

export type PettyCashTransactionType =
    | 'opening'
    | 'disbursement'
    | 'replenishment'
    | 'return';

export type PettyCashTransactionStatus = 'draft' | 'posted' | 'cancelled';

export interface PettyCashTransaction {
    id: number;
    ulid: string;
    transaction_number: string | null;
    type: PettyCashTransactionType;
    status: PettyCashTransactionStatus;
    transaction_date: string;
    amount: string;
    description: string;
    has_receipt: boolean;
    posted_at: string | null;
    fund: { id: number; ulid: string; code: string; name: string } | null;
    branch: { id: number; name: string } | null;
    expense_category: {
        id: number;
        ulid: string;
        code: string;
        name: string;
    } | null;
    department: { id: number; name: string } | null;
    counterpart_account: TreasuryAccountRef | null;
    journal_entry_id: number | null;
    reversal_journal_entry_id: number | null;
    creator: { id: number; name: string } | null;
    created_at: string | null;
    updated_at: string | null;
}

export interface PettyCashTransactionFormData {
    petty_cash_fund_id: string;
    type: PettyCashTransactionType;
    transaction_date: string;
    amount: string;
    description: string;
    expense_category_id: string;
    counterpart_account_id: string;
    receipt_upload_id: string;
}

export interface PettyCashReplenishmentSummary {
    imprest_limit: string;
    current_balance: string;
    replenish_amount: string;
    needs_replenishment: boolean;
}

export type CashAdvanceStatus =
    | 'draft'
    | 'pending_approval'
    | 'approved'
    | 'disbursed'
    | 'partially_settled'
    | 'settled'
    | 'cancelled';

export interface NamedRef {
    id: number;
    name: string;
}

export interface CashAdvance {
    id: number;
    ulid: string;
    advance_number: string;
    status: CashAdvanceStatus;
    request_date: string;
    needed_date: string | null;
    currency: string;
    exchange_rate: string;
    amount: string;
    base_amount: string;
    settled_amount: string;
    returned_amount: string;
    purpose: string;
    disbursed_at: string | null;
    settled_at: string | null;
    rejection_reason: string | null;
    employee: NamedRef | null;
    branch: NamedRef | null;
    department: NamedRef | null;
    payment_account: TreasuryAccountRef | null;
    creator: NamedRef | null;
    created_at: string | null;
    updated_at: string | null;
}

export interface CashAdvanceFormData {
    employee_id: string;
    request_date: string;
    needed_date: string;
    currency: string;
    exchange_rate: string;
    amount: string;
    purpose: string;
}

export type ExpenseClaimStatus =
    | 'draft'
    | 'pending_approval'
    | 'approved'
    | 'posted'
    | 'paid'
    | 'rejected'
    | 'cancelled';

export interface ExpenseClaimLine {
    id: number;
    expense_category: {
        id: number;
        ulid: string;
        code: string;
        name: string;
    } | null;
    department_id: number | null;
    expense_date: string;
    description: string;
    amount: string;
    base_amount: string;
    has_receipt: boolean;
}

export interface ExpenseClaim {
    id: number;
    ulid: string;
    claim_number: string;
    status: ExpenseClaimStatus;
    claim_date: string;
    currency: string;
    exchange_rate: string;
    total_amount: string;
    base_total_amount: string;
    excess_return_amount: string;
    excess_reimburse_amount: string;
    notes: string | null;
    rejection_reason: string | null;
    posted_at: string | null;
    paid_at: string | null;
    employee: NamedRef | null;
    cash_advance: { id: number; ulid: string; advance_number: string } | null;
    branch: NamedRef | null;
    department: NamedRef | null;
    lines: ExpenseClaimLine[];
    creator: NamedRef | null;
    created_at: string | null;
    updated_at: string | null;
}

export interface ExpenseClaimLineFormData {
    expense_category_id: string;
    expense_date: string;
    description: string;
    amount: string;
    requires_receipt: boolean;
    receipt_upload: ChunkedUploadResult | null;
}

export interface ExpenseClaimFormData {
    employee_id: string;
    cash_advance_id: string;
    claim_date: string;
    currency: string;
    exchange_rate: string;
    notes: string;
    lines: ExpenseClaimLineFormData[];
}

export interface CommercialRateResolution {
    from_currency: string;
    to_currency: string;
    rate: string;
    effective_from: string | null;
    effective_to: string | null;
}
