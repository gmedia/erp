export type PayrollComponentType = 'earning' | 'deduction' | 'benefit_in_kind';

export type PayrollCalculationType =
    'fixed' | 'overtime' | 'prorated' | 'manual';

export interface PayrollComponent {
    id: number;
    ulid: string;
    code: string;
    name: string;
    type: PayrollComponentType;
    is_taxable: boolean;
    is_bpjs_kesehatan_base: boolean;
    is_bpjs_ketenagakerjaan_base: boolean;
    is_fixed_allowance: boolean;
    calculation_type: PayrollCalculationType;
    gl_account_id: number | null;
    sort_order: number;
    is_active: boolean;
}

export interface PayrollComponentFormData {
    code: string;
    name: string;
    type: string;
    calculation_type: string;
    is_taxable: boolean;
    is_bpjs_kesehatan_base: boolean;
    is_bpjs_ketenagakerjaan_base: boolean;
    is_fixed_allowance: boolean;
    sort_order: string;
    is_active: boolean;
}

export interface EmployeeSalaryComponent {
    id: number;
    ulid: string;
    employee_id: number;
    employee?: { id: number; name: string };
    payroll_component_id: number;
    payroll_component?: { id: number; code: string; name: string };
    amount: string;
    effective_from: string;
    effective_to: string | null;
    is_active: boolean;
    notes: string | null;
}

export interface EmployeeSalaryComponentFormData {
    employee_id: string;
    payroll_component_id: string;
    amount: string;
    effective_from: string;
    effective_to: string;
    is_active: boolean;
    notes: string;
}

export interface Pph21TerBracket {
    id: number;
    ulid: string;
    category: string;
    gross_from: string;
    gross_to: string | null;
    rate_percent: string;
    effective_from: string;
    effective_to: string | null;
    is_active: boolean;
}

export interface Pph21ProgressiveBracket {
    id: number;
    ulid: string;
    taxable_from: string;
    taxable_to: string | null;
    rate_percent: string;
    effective_from: string;
    effective_to: string | null;
    is_active: boolean;
}

export interface Pph21PtkpConfig {
    id: number;
    ulid: string;
    ptkp_code: string;
    ter_category: string;
    annual_ptkp_amount: string;
    biaya_jabatan_rate_percent: string;
    biaya_jabatan_monthly_cap: string;
    biaya_jabatan_annual_cap: string;
    effective_from: string;
    effective_to: string | null;
    is_active: boolean;
}

export interface BpjsRateConfig {
    id: number;
    ulid: string;
    program: string;
    name: string;
    employer_rate_percent: string;
    employee_rate_percent: string;
    wage_cap: string | null;
    employer_is_taxable_object: boolean;
    employee_is_tax_deductible: boolean;
    effective_from: string;
    effective_to: string | null;
    is_active: boolean;
}

export type PayrollRunType = 'regular' | 'thr' | 'bonus' | 'off_cycle';

export interface PayrollRun {
    id: number;
    ulid: string;
    document_number: string;
    branch_id: number;
    branch?: { id: number; name: string } | null;
    company_id: number | null;
    period_year: number;
    period_month: number;
    run_type: PayrollRunType;
    holiday_date: string | null;
    status: string;
    total_gross: string;
    total_tax_pph21: string;
    total_bpjs_employer: string;
    total_bpjs_employee: string;
    total_deductions: string;
    total_net_pay: string;
    employee_count: number;
    calculated_at: string | null;
    approved_at: string | null;
    notes: string | null;
}

export interface PayrollRunFormData {
    branch_id: string;
    period_year: string;
    period_month: string;
    run_type: string;
    holiday_date: string;
    notes: string;
}

export interface PayslipLine {
    code: string;
    name: string;
    category: string;
    is_taxable: boolean;
    amount: string;
}

export interface PayrollItem {
    id: number;
    ulid: string;
    employee_name: string | null;
    ptkp_status: string | null;
    ter_category: string | null;
    tax_calculation_method: string | null;
    bank_name: string | null;
    bank_account_holder: string | null;
    bank_account_number: string | null;
    nik: string | null;
    npwp: string | null;
    coretax_export_status: string | null;
    base_salary: string;
    taxable_allowances: string;
    non_taxable_allowances: string;
    overtime_amount: string;
    thr_bonus_amount: string;
    gross_income: string;
    bpjs_jkk_employer: string;
    bpjs_jkm_employer: string;
    bpjs_jkn_employer: string;
    bpjs_jht_employer: string;
    bpjs_jp_employer: string;
    bpjs_jkn_employee: string;
    bpjs_jht_employee: string;
    bpjs_jp_employee: string;
    pph21_amount: string;
    gross_up_allowance: string;
    other_deductions: string;
    net_pay: string;
    lines?: PayslipLine[];
}

export interface PayslipResponse {
    data: PayrollItem;
    run: Pick<
        PayrollRun,
        | 'ulid'
        | 'document_number'
        | 'period_year'
        | 'period_month'
        | 'run_type'
        | 'status'
    >;
}

export interface PayrollTaxPreviewResult {
    mode: 'monthly' | 'december';
    pph21: Record<string, string | number | null>;
    bpjs: {
        total_employer: string;
        total_employee: string;
        programs: Array<{
            program: string;
            name: string;
            employer_amount: string;
            employee_amount: string;
        }>;
    } | null;
}

export interface TaxSimulationFormData {
    mode: string;
    as_of_date: string;
    ptkp_code: string;
    method: string;
    taxable_gross: string;
    ytd_taxable_gross: string;
    ytd_employee_jht_jp: string;
    ytd_pph21_paid: string;
    months_worked: string;
    bpjs_wage: string;
}
