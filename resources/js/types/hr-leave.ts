export interface HrLeaveTypeRef {
    id: number;
    ulid: string;
    code: string;
    name: string;
    requires_attachment?: boolean;
}

export interface LeaveType extends HrLeaveTypeRef {
    default_days_per_year: string;
    is_paid: boolean;
    requires_attachment: boolean;
    carry_over_max_days: string;
    is_active: boolean;
    created_at?: string;
    updated_at?: string;
}

export type LeaveRequestStatus =
    | 'draft'
    | 'pending_approval'
    | 'approved'
    | 'rejected'
    | 'cancelled';

export interface LeaveRequest {
    id: number;
    ulid: string;
    request_number: string;
    employee_id: number;
    employee: { id: number; name: string } | null;
    branch_id: number | null;
    branch: { id: number; name: string } | null;
    company_id: number | null;
    leave_type_id: number;
    leave_type: HrLeaveTypeRef;
    start_date: string;
    end_date: string;
    total_days: string;
    is_half_day: boolean;
    reason: string | null;
    attachment_path: string | null;
    status: LeaveRequestStatus;
    is_locked_by_payroll: boolean;
    approved_at: string | null;
    rejection_reason: string | null;
}

export interface EmployeeLeaveBalance {
    id: number;
    ulid: string;
    employee_id: number;
    employee: { id: number; name: string } | null;
    leave_type_id: number;
    leave_type: HrLeaveTypeRef | null;
    year: number;
    entitled_days: string;
    carried_over_days: string;
    used_days: string;
    pending_days: string;
    available_days: string;
}

export interface LeaveTypeFormData {
    code: string;
    name: string;
    default_days_per_year: string;
    is_paid: boolean;
    requires_attachment: boolean;
    carry_over_max_days: string;
    is_active: boolean;
}

export interface EmployeeLeaveBalanceFormData {
    employee_id: string;
    leave_type_id: string;
    year: string;
    entitled_days: string;
    carried_over_days: string;
    used_days: string;
    pending_days: string;
}

export interface LeaveRequestFormData {
    employee_id: string;
    leave_type_id: string;
    start_date: string;
    end_date: string;
    is_half_day: boolean;
    reason: string;
    attachment_upload_id: string;
}
