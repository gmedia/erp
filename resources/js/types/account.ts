import { type EntityWithId } from './entity';

export type AccountType =
    'asset' | 'liability' | 'equity' | 'revenue' | 'expense';
export type NormalBalance = 'debit' | 'credit';

export const INCOME_STATEMENT_CATEGORIES = [
    'operating',
    'investing',
    'financing',
    'income_tax',
    'discontinued',
] as const;
export type IncomeStatementCategory =
    (typeof INCOME_STATEMENT_CATEGORIES)[number];

export interface Account extends EntityWithId {
    ulid: string;
    coa_version_id: number;
    parent_id: number | null;
    code: string;
    name: string;
    type: AccountType;
    sub_type: string | null;
    income_statement_category: IncomeStatementCategory | null;
    normal_balance: NormalBalance;
    level: number;
    is_active: boolean;
    is_cash_flow: boolean;
    description: string | null;
    created_at: string;
    updated_at: string;
    parent?: Account | null;
}
