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
