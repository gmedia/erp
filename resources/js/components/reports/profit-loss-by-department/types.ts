export type ProfitLossByDepartmentColumn = {
    key: string;
    id: number | null;
    name: string | null;
};

export type ProfitLossByDepartmentAccount = {
    id: number;
    code: string;
    name: string;
    type: 'revenue' | 'expense';
    normal_balance: 'debit' | 'credit';
    level: number;
    parent_id: number | null;
    by_department: Record<string, number>;
    total: number;
};

export type ProfitLossByDepartmentTotal = {
    by_department: Record<string, number>;
    total: number;
};

export type ProfitLossByDepartmentTotals = {
    revenue: ProfitLossByDepartmentTotal;
    expense: ProfitLossByDepartmentTotal;
    net_income: ProfitLossByDepartmentTotal;
};

export type ProfitLossByDepartmentReport = {
    departments: ProfitLossByDepartmentColumn[];
    revenues: ProfitLossByDepartmentAccount[];
    expenses: ProfitLossByDepartmentAccount[];
    totals: ProfitLossByDepartmentTotals;
};
