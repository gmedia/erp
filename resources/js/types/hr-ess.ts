import { type LeaveRequestStatus } from '@/types/hr-leave';

/** Absensi pribadi dari `/api/ess/attendance` (kunci URL publik: `ulid`). */
export interface EssAttendanceRecord {
    id: number;
    ulid: string;
    attendance_date: string;
    clock_in_at: string | null;
    clock_out_at: string | null;
    status: string;
    late_minutes: number | null;
    early_leave_minutes: number | null;
    work_minutes: number | null;
    source: string;
    notes: string | null;
    is_locked_by_payroll: boolean;
}

export type EssOvertimeDayType =
    | 'workday'
    | 'weekend_5day'
    | 'weekend_6day'
    | 'holiday';

/** Pengajuan lembur pribadi dari `/api/ess/overtime-requests`. */
export interface EssOvertimeRequest {
    id: number;
    ulid: string;
    request_number: string;
    overtime_date: string;
    start_time: string;
    end_time: string;
    is_overnight: boolean;
    day_type: EssOvertimeDayType;
    duration_minutes: number;
    reason: string;
    status: LeaveRequestStatus;
    is_locked_by_payroll: boolean;
    rejection_reason: string | null;
}

export interface EssOvertimeFormData {
    overtime_date: string;
    start_time: string;
    end_time: string;
    is_overnight: boolean;
    day_type: string;
    reason: string;
}

export interface EssLeaveFormData {
    leave_type_id: string;
    start_date: string;
    end_date: string;
    is_half_day: boolean;
    reason: string;
    attachment_upload_id: string;
}

export interface EssPayslipRun {
    id: number;
    ulid: string;
    document_number: string;
    period_year: number;
    period_month: number;
    run_type: string;
    status: string;
}

export interface EssPayslipLine {
    code: string;
    name: string;
    category: string;
    is_taxable: boolean;
    amount: string;
}

/**
 * Slip gaji pribadi. NIK, NPWP, dan rekening selalu berbentuk masked dari server
 * (UU PDP); klien tidak pernah menerima nilai penuh lewat jalur ESS.
 */
export interface EssPayslip {
    id: number;
    ulid: string;
    ptkp_status: string;
    ter_category: string | null;
    tax_calculation_method: string;
    bank_name: string | null;
    bank_account_holder: string | null;
    nik: string | null;
    npwp: string | null;
    bank_account_number: string | null;
    unpaid_leave_days: string;
    overtime_hours: string;
    base_salary: string;
    taxable_allowances: string;
    non_taxable_allowances: string;
    overtime_amount: string;
    thr_bonus_amount: string;
    gross_income: string;
    gross_up_allowance: string;
    bpjs_jkn_employee: string;
    bpjs_jht_employee: string;
    bpjs_jp_employee: string;
    pph21_amount: string;
    other_deductions: string;
    net_pay: string;
    lines?: EssPayslipLine[];
    run: EssPayslipRun | null;
}
