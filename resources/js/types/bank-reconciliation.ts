export interface BankReconciliationItem {
    id?: number;
    journal_entry_id?: number;
    journal_entry_number?: string;
    transaction_date: string;
    description: string;
    debit: number;
    credit: number;
    type: string;
    is_reconciled: boolean;
    reference?: string | null;
    account_id?: number | null;
    account?: {
        id: number;
        code: string;
        name: string;
    } | null;
}

export interface BankStatementLineMatchedJournalEntryLine {
    id: number;
    debit: string;
    credit: string;
    memo: string | null;
    journal_entry: {
        id: number;
        entry_number: string;
        entry_date: string;
        reference: string | null;
        description: string | null;
    } | null;
}

export type BankStatementLineMatchStatus =
    | 'unmatched'
    | 'proposed'
    | 'matched'
    | 'ignored';

export interface BankStatementLine {
    id: number;
    ulid: string;
    bank_statement_import_id: number;
    bank_statement_import_ulid: string;
    transaction_date: string;
    value_date: string | null;
    reference_number: string | null;
    description: string | null;
    debit_amount: string;
    credit_amount: string;
    net_amount: string;
    running_balance: string | null;
    line_hash: string;
    match_status: BankStatementLineMatchStatus;
    matched_journal_entry_line_id: number | null;
    matched_journal_entry_line: BankStatementLineMatchedJournalEntryLine | null;
    created_at: string | null;
}

export interface BankStatementLineListMeta {
    current_page: number;
    per_page: number;
    total: number;
    last_page: number;
    status_counts: {
        unmatched: number;
        proposed: number;
        matched: number;
        ignored: number;
    };
}

export interface BankReconciliationRule {
    id: number;
    ulid: string;
    company_id: number;
    bank_account_id: number | null;
    bank_account: {
        id: number;
        code: string;
        name: string;
    } | null;
    name: string;
    priority: number;
    is_active: boolean;
    date_tolerance_days: number;
    amount_tolerance: string;
    reference_pattern: string | null;
    description_keyword: string | null;
    auto_confirm_exact: boolean;
    created_at: string | null;
    updated_at: string | null;
}

export interface UnmatchedJournalLine {
    id: number;
    account_id: number;
    debit: number;
    credit: number;
    memo: string | null;
    journal_entry: {
        id: number;
        entry_date: string;
        reference: string | null;
        description: string;
        entry_number: string;
    };
}

export interface BankReconciliation {
    id: number;
    ulid: string;
    reconciliation_date: string;
    account_id: number;
    account?: {
        id: number;
        code: string;
        name: string;
    };
    fiscal_year_id: number;
    fiscal_year?: {
        id: number;
        name: string;
    };
    branch_id?: number | null;
    branch?: {
        id: number;
        name: string;
    } | null;
    period_start: string;
    period_end: string;
    statement_balance: number;
    book_balance: number;
    reconciled_balance: number;
    difference: number;
    status: 'in_progress' | 'completed';
    notes?: string | null;
    items: BankReconciliationItem[];
    completed_at?: string | null;
    completed_by?: {
        id: number;
        name: string;
    } | null;
    created_by: {
        id: number;
        name: string;
    };
    created_at: string;
    updated_at: string;
}
