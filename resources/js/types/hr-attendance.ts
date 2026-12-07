export const ATTENDANCE_STATUSES = [
    'present',
    'late',
    'absent',
    'leave',
    'holiday',
    'half_day',
] as const;

export type AttendanceStatus = (typeof ATTENDANCE_STATUSES)[number];

export interface AttendanceRecordItem {
    id: number;
    ulid: string;
    employee_id: number;
    employee_name?: string | null;
    employee_code?: string | null;
    branch_id: number;
    branch_name?: string | null;
    work_shift_id: number | null;
    work_shift_name?: string | null;
    attendance_date: string;
    clock_in_at: string | null;
    clock_out_at: string | null;
    status: AttendanceStatus;
    late_minutes: number;
    early_leave_minutes: number;
    work_minutes: number;
    source: string;
    notes: string | null;
    is_locked_by_payroll: boolean;
}

export interface WorkShiftItem {
    id: number;
    ulid: string;
    code: string;
    name: string;
    start_time: string;
    end_time: string;
    break_minutes: number;
    late_grace_minutes: number;
    early_leave_grace_minutes: number;
    is_overnight: boolean;
    is_active: boolean;
}

export interface PublicHolidayItem {
    id: number;
    ulid: string;
    holiday_date: string;
    name: string;
    branch_id: number | null;
    branch_name?: string | null;
    is_national: boolean;
    is_cuti_bersama: boolean;
    notes: string | null;
}

export interface AttendanceMonthlySummaryRow {
    employee_id: number;
    employee_name: string;
    present_days: number;
    late_days: number;
    absent_days: number;
    leave_days: number;
    total_late_minutes: number;
    total_work_minutes: number;
}

export interface AttendancePayload {
    employee_id: number;
    branch_id: number;
    work_shift_id: number | null;
    attendance_date: string;
    status: AttendanceStatus;
    clock_in_at: string | null;
    clock_out_at: string | null;
    notes: string | null;
}

export interface WorkShiftPayload {
    code: string;
    name: string;
    start_time: string;
    end_time: string;
    break_minutes: number;
    late_grace_minutes: number;
    early_leave_grace_minutes: number;
    /** Opsional: backend menurunkannya dari urutan jam masuk dan pulang. */
    is_overnight?: boolean;
    is_active: boolean;
}

export interface PublicHolidayPayload {
    holiday_date: string;
    name: string;
    branch_id: number | null;
    is_cuti_bersama: boolean;
    notes: string | null;
}
