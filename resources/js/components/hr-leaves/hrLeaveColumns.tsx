'use client';

import { type TranslatableLabel } from '@/components/common/TranslatedText';
import {
    type EmployeeLeaveBalance,
    type LeaveRequest,
    type LeaveType,
} from '@/types/hr-leave';
import {
    createActionsColumn,
    createBadgeColumn,
    createDateColumn,
    createNumberColumn,
    createTextColumn,
} from '@/utils/columns';
import { type ColumnDef } from '@tanstack/react-table';

export const hrLeaveLabel = (
    key: string,
    fallback: string,
): TranslatableLabel => ({
    key: `page.hr_leaves.${key}`,
    fallback,
});

export type LeaveRequestRow = LeaveRequest & {
    employee_name: string;
    leave_type_name: string;
};

export function toLeaveRequestRow(item: LeaveRequest): LeaveRequestRow {
    return {
        ...item,
        employee_name: item.employee?.name ?? '-',
        leave_type_name: item.leave_type?.name ?? '-',
    };
}

export type EmployeeLeaveBalanceRow = EmployeeLeaveBalance & {
    employee_name: string;
    leave_type_name: string;
};

export function toBalanceRow(
    item: EmployeeLeaveBalance,
): EmployeeLeaveBalanceRow {
    return {
        ...item,
        employee_name: item.employee?.name ?? '-',
        leave_type_name: item.leave_type?.name ?? '-',
    };
}

export type LeaveTypeRow = LeaveType & {
    paid_label: string;
    attachment_label: string;
    active_label: string;
};

export function toLeaveTypeRow(
    item: LeaveType,
    labels: { yes: string; no: string; active: string; inactive: string },
): LeaveTypeRow {
    return {
        ...item,
        paid_label: item.is_paid ? labels.yes : labels.no,
        attachment_label: item.requires_attachment ? labels.yes : labels.no,
        active_label: item.is_active ? labels.active : labels.inactive,
    };
}

export interface RowAccess<T> {
    canEdit: boolean;
    canDelete: boolean;
    onView?: (item: T) => void;
    onEdit: (item: T) => void;
    onDelete: (item: T) => void;
}

function rowActions<T>(access: RowAccess<T>) {
    return {
        onView: access.onView,
        onEdit: access.canEdit ? access.onEdit : undefined,
        onDelete: access.canDelete ? access.onDelete : undefined,
    };
}

export function leaveRequestColumns(
    access: RowAccess<LeaveRequestRow>,
): ColumnDef<LeaveRequestRow>[] {
    return [
        createTextColumn<LeaveRequestRow>({
            accessorKey: 'request_number',
            label: hrLeaveLabel('col_request_number', 'Request No.'),
            primary: true,
            mobile: 'title',
            description: (row) => row.employee_name,
        }),
        createTextColumn<LeaveRequestRow>({
            accessorKey: 'leave_type_name',
            label: hrLeaveLabel('col_leave_type', 'Leave type'),
            mobile: 'detail',
        }),
        createDateColumn<LeaveRequestRow>({
            accessorKey: 'start_date',
            label: hrLeaveLabel('form_start_date', 'Start date'),
            mobile: 'detail',
        }),
        createDateColumn<LeaveRequestRow>({
            accessorKey: 'end_date',
            label: hrLeaveLabel('form_end_date', 'End date'),
            mobile: 'detail',
        }),
        createNumberColumn<LeaveRequestRow>({
            accessorKey: 'total_days',
            label: hrLeaveLabel('col_days', 'Days'),
            mobile: 'detail',
        }),
        createBadgeColumn<LeaveRequestRow>({
            accessorKey: 'status',
            label: hrLeaveLabel('col_status', 'Status'),
            mobile: 'badge',
        }),
        createActionsColumn<LeaveRequestRow>({
            ...rowActions(access),
            canEdit: (row) =>
                row.status === 'draft' && !row.is_locked_by_payroll,
            canDelete: (row) =>
                row.status === 'draft' && !row.is_locked_by_payroll,
        }),
    ];
}

export function employeeLeaveBalanceColumns(
    access: RowAccess<EmployeeLeaveBalanceRow>,
): ColumnDef<EmployeeLeaveBalanceRow>[] {
    return [
        createTextColumn<EmployeeLeaveBalanceRow>({
            accessorKey: 'employee_name',
            label: hrLeaveLabel('col_employee', 'Employee'),
            primary: true,
            mobile: 'title',
            description: (row) => row.leave_type_name,
        }),
        createTextColumn<EmployeeLeaveBalanceRow>({
            accessorKey: 'year',
            label: hrLeaveLabel('col_year', 'Year'),
            mobile: 'detail',
        }),
        createNumberColumn<EmployeeLeaveBalanceRow>({
            accessorKey: 'entitled_days',
            label: hrLeaveLabel('col_entitled', 'Quota'),
            mobile: 'detail',
        }),
        createNumberColumn<EmployeeLeaveBalanceRow>({
            accessorKey: 'used_days',
            label: hrLeaveLabel('col_used', 'Used'),
            mobile: 'detail',
        }),
        createNumberColumn<EmployeeLeaveBalanceRow>({
            accessorKey: 'pending_days',
            label: hrLeaveLabel('col_pending', 'Pending'),
            mobile: 'hidden',
        }),
        createNumberColumn<EmployeeLeaveBalanceRow>({
            accessorKey: 'available_days',
            label: hrLeaveLabel('col_available', 'Remaining'),
            mobile: 'badge',
        }),
        createActionsColumn<EmployeeLeaveBalanceRow>(rowActions(access)),
    ];
}

export function leaveTypeColumns(
    access: RowAccess<LeaveTypeRow>,
): ColumnDef<LeaveTypeRow>[] {
    return [
        createTextColumn<LeaveTypeRow>({
            accessorKey: 'name',
            label: hrLeaveLabel('col_name', 'Name'),
            primary: true,
            mobile: 'title',
            description: (row) => row.code,
        }),
        createNumberColumn<LeaveTypeRow>({
            accessorKey: 'default_days_per_year',
            label: hrLeaveLabel('col_annual_quota', 'Annual quota'),
            mobile: 'detail',
        }),
        createTextColumn<LeaveTypeRow>({
            accessorKey: 'paid_label',
            label: hrLeaveLabel('col_paid', 'Paid'),
            mobile: 'detail',
        }),
        createTextColumn<LeaveTypeRow>({
            accessorKey: 'attachment_label',
            label: hrLeaveLabel('col_requires_attachment', 'Attachment'),
            mobile: 'hidden',
        }),
        createBadgeColumn<LeaveTypeRow>({
            accessorKey: 'active_label',
            label: hrLeaveLabel('col_active', 'Status'),
            mobile: 'badge',
        }),
        createActionsColumn<LeaveTypeRow>(rowActions(access)),
    ];
}
