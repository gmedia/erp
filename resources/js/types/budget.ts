export interface Budget {
    id: number;
    ulid: string;
    fiscal_year_id: number;
    name: string;
    description: string | null;
    budget_type: string;
    status: string;
    revision_number?: number;
    total_amount: number;
    approved_by: number | null;
    approved_at: string | null;
    created_by: number;
    created_at: string;
    updated_at: string;
    fiscal_year?: { id: number; name: string };
    creator?: { id: number; name: string };
    approver?: { id: number; name: string } | null;
    lines?: BudgetLine[];
}

export interface BudgetLine {
    id?: number;
    account_id: number;
    account?: { id: number; code: string; name: string };
    period_start: string;
    period_end: string;
    allocated_amount: number;
    notes: string | null;
}

export interface BudgetVarianceItem {
    account_id: number;
    account_code: string;
    account_name: string;
    account_type: string;
    period_start: string;
    period_end: string;
    allocated: number;
    actual: number;
    available: number;
    variance_percent: number | null;
    status: 'within_budget' | 'warning' | 'over_budget';
}

export interface BudgetRevisionLine {
    id: number;
    budget_line_id: number | null;
    account_id: number;
    account?: { id: number; code: string; name: string } | null;
    previous_amount: string;
    new_amount: string;
    delta_amount: string;
    notes: string | null;
}

export interface BudgetRevision {
    id: number;
    ulid: string;
    company_id: number;
    branch_id: number | null;
    budget_id: number;
    budget: {
        id: number;
        ulid: string;
        name: string;
        status: string;
        revision_number: number;
        total_amount: string;
    } | null;
    revision_number: number;
    reason: string;
    status: 'draft' | 'approved' | 'rejected';
    requested_by: { id: number; name: string } | null;
    reviewed_by: { id: number; name: string } | null;
    reviewed_at: string | null;
    review_notes: string | null;
    previous_total_amount: string;
    new_total_amount: string;
    delta_amount: string;
    lines?: BudgetRevisionLine[];
    created_at: string;
    updated_at: string;
}

export interface BudgetThresholdAlert {
    id: number;
    ulid: string;
    company_id: number;
    branch_id: number | null;
    budget_id: number;
    budget: { id: number; ulid: string; name: string; status: string } | null;
    budget_line_id: number | null;
    budget_line: {
        id: number;
        account_id: number;
        account_code: string | null;
        account_name: string | null;
        period_start: string;
        period_end: string;
    } | null;
    threshold_percent: number;
    period_key: string;
    budget_amount: string;
    actual_amount: string;
    committed_amount: string;
    utilization_percent: string;
    status: 'open' | 'acknowledged';
    triggered_at: string;
    acknowledged_by: { id: number; name: string } | null;
    acknowledged_at: string | null;
    created_at: string;
    updated_at: string;
}

export interface BudgetRevisionPaginatedResponse {
    data: BudgetRevision[];
    meta: {
        current_page: number;
        last_page: number;
        per_page: number;
        total: number;
    };
}

export interface BudgetAlertPaginatedResponse {
    data: BudgetThresholdAlert[];
    meta: {
        current_page: number;
        last_page: number;
        per_page: number;
        total: number;
    };
}
