// Kontrak API Konsolidasi Grup (T4D-PR5, #1098). Semua nilai uang berupa string desimal.

export type ConsolidationRunStatus = 'draft' | 'completed' | 'locked';

export type ConsolidationStatementKey =
    | 'trial_balance'
    | 'income_statement'
    | 'balance_sheet';

export type ConsolidationAccountType =
    | 'asset'
    | 'liability'
    | 'equity'
    | 'revenue'
    | 'expense';

export type ConsolidationEliminationType =
    | 'auto_ic_balance'
    | 'auto_ic_pnl'
    | 'manual_unrealized_profit'
    | 'manual_investment_equity'
    | 'manual_other';

export const MANUAL_ELIMINATION_TYPES = [
    'manual_unrealized_profit',
    'manual_investment_equity',
    'manual_other',
] as const;

export interface ConsolidationRunSummary {
    id: number;
    ulid: string;
    run_number: string;
    status: ConsolidationRunStatus;
    parent_company_id: number;
    parent_company: { id: number; ulid: string; code: string; name: string };
    fiscal_year_id: number;
    fiscal_year: { id: number; name: string };
    as_of_date: string;
    reporting_currency_id: number;
    reporting_currency: { id: number; code: string; name: string };
    notes: string | null;
    locked_at: string | null;
    created_at: string | null;
}

export interface ConsolidationRateSnapshot {
    company_id: number;
    company_code: string | null;
    company_name: string | null;
    ownership_percentage: string;
    consolidation_method: string;
    functional_currency_code: string;
    reporting_currency_code: string;
    closing_rate: string;
    average_rate: string;
    historical_rate: string;
    rate_as_of_date: string;
}

export interface ConsolidationElimination {
    id?: number;
    ulid: string | null;
    elimination_type: ConsolidationEliminationType;
    source_company_id: number | null;
    target_company_id: number | null;
    debit_account_code: string;
    credit_account_code: string;
    amount: string;
    description: string | null;
    is_automatic: boolean;
}

export interface ConsolidationEntityAccount {
    code: string;
    name: string;
    type: ConsolidationAccountType;
    native_balance: string;
    rate: string;
    translated_balance: string;
}

export interface ConsolidationEntitySplit {
    nci_equity: string;
    nci_net_income: string;
    nci_cta: string;
    nci_by_account: Record<string, string>;
    controlling_cye: string;
    controlling_cta: string;
    controlling_equity: string;
}

export interface ConsolidationEntity {
    company_id: number;
    company_code: string | null;
    company_name: string | null;
    functional_currency_code: string;
    reporting_currency_code: string;
    ownership_percentage: string;
    consolidation_method: string;
    accounts: ConsolidationEntityAccount[];
    totals: { cye: string; cta: string; total_equity: string };
    split: ConsolidationEntitySplit;
}

export interface ConsolidationLine {
    code: string;
    name: string;
    type: ConsolidationAccountType;
    balance: string;
}

export interface ConsolidationTrialBalanceRow {
    code: string;
    name: string;
    type: ConsolidationAccountType;
    debit: string;
    credit: string;
}

export interface ConsolidationSummary {
    total_assets: string;
    total_liabilities: string;
    controlling_equity: string;
    controlling_cta: string;
    controlling_cye: string;
    nci_equity: string;
    nci_net_income: string;
    total_equity_and_nci: string;
    balance_diff: string;
    total_eliminations: string;
}

export interface ConsolidationReport {
    as_of_date: string;
    reporting_currency_code: string | null;
    entities: ConsolidationEntity[];
    eliminations: ConsolidationElimination[];
    trial_balance: {
        rows: ConsolidationTrialBalanceRow[];
        total_debit: string;
        total_credit: string;
        difference: string;
    };
    income_statement: {
        revenue: ConsolidationLine[];
        expenses: ConsolidationLine[];
        total_revenue: string;
        total_expenses: string;
        consolidated_net_income: string;
        net_income_attributable_to_owners: string;
        net_income_attributable_to_nci: string;
    };
    balance_sheet: {
        assets: ConsolidationLine[];
        liabilities: ConsolidationLine[];
        equity: ConsolidationLine[];
        total_assets: string;
        total_liabilities: string;
        equity_accounts: string;
        controlling_net_income: string;
        controlling_equity: string;
        non_controlling_interest: {
            code: string;
            name: string;
            balance: string;
        };
        total_equity_and_nci: string;
        total_liabilities_and_equity: string;
        balance_diff: string;
    };
    summary: ConsolidationSummary;
}

export interface ConsolidationRunDetail extends ConsolidationRunSummary {
    summary: ConsolidationSummary | null;
    rate_snapshots: ConsolidationRateSnapshot[];
    eliminations: ConsolidationElimination[];
    report: ConsolidationReport;
}
