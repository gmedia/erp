/** Satu baris laporan profitabilitas proyek; nominal berupa string desimal dari API (BCMath). */
export interface ProjectProfitabilityRow {
    project_id: number;
    ulid: string;
    project_number: string;
    name: string;
    status: string;
    billing_type: string;
    branch_id: number | null;
    customer: { id: number; name: string } | null;
    contract_value: string;
    budget_amount: string;
    actual_labor_cost: string;
    actual_expense_cost: string;
    total_actual_cost: string;
    pending_expense_cost: string;
    recognized_revenue: string;
    billed_revenue: string;
    gross_margin: string;
    gross_margin_percent: string | null;
    budget_variance: string;
    budget_utilization_percent: string | null;
}

/** Total KPI atas seluruh hasil filter (bukan hanya halaman aktif). */
export interface ProjectProfitabilityTotals {
    project_count: number;
    contract_value: string;
    budget_amount: string;
    actual_labor_cost: string;
    actual_expense_cost: string;
    total_actual_cost: string;
    recognized_revenue: string;
    billed_revenue: string;
    gross_margin: string;
    gross_margin_percent: string | null;
    budget_variance: string;
}
