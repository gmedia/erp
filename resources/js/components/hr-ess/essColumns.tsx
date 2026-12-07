'use client';

import {
    type EssAttendanceRecord,
    type EssOvertimeRequest,
    type EssPayslip,
} from '@/types/hr-ess';
import { type LeaveRequest } from '@/types/hr-leave';
import {
    createActionsColumn,
    createBadgeColumn,
    createCurrencyColumn,
    createDateColumn,
    createNumberColumn,
    createTextColumn,
} from '@/utils/columns';
import { formatMonth, formatTime } from '@/utils/formatters';
import { type ColumnDef } from '@tanstack/react-table';
import { essLabel } from './essLabels';

type Viewable<T> = { onView?: (row: T) => void };

export type EssAttendanceRow = EssAttendanceRecord & {
    clock_in_label: string;
    clock_out_label: string;
};

export function toEssAttendanceRow(
    item: EssAttendanceRecord,
): EssAttendanceRow {
    return {
        ...item,
        clock_in_label: formatTime(item.clock_in_at),
        clock_out_label: formatTime(item.clock_out_at),
    };
}

export function essAttendanceColumns(): ColumnDef<EssAttendanceRow>[] {
    return [
        createDateColumn<EssAttendanceRow>({
            accessorKey: 'attendance_date',
            label: essLabel('col_date', 'Date'),
            mobile: 'title',
            enableSorting: false,
        }),
        createTextColumn<EssAttendanceRow>({
            accessorKey: 'clock_in_label',
            label: essLabel('col_clock_in', 'Clock in'),
            mobile: 'detail',
            enableSorting: false,
        }),
        createTextColumn<EssAttendanceRow>({
            accessorKey: 'clock_out_label',
            label: essLabel('col_clock_out', 'Clock out'),
            mobile: 'detail',
            enableSorting: false,
        }),
        createNumberColumn<EssAttendanceRow>({
            accessorKey: 'late_minutes',
            label: essLabel('col_late_minutes', 'Late (min)'),
            mobile: 'detail',
            enableSorting: false,
        }),
        createBadgeColumn<EssAttendanceRow>({
            accessorKey: 'status',
            label: essLabel('col_status', 'Status'),
            mobile: 'badge',
            enableSorting: false,
        }),
    ];
}

export type EssLeaveRow = LeaveRequest & { leave_type_name: string };

export function toEssLeaveRow(item: LeaveRequest): EssLeaveRow {
    return { ...item, leave_type_name: item.leave_type?.name ?? '-' };
}

export function essLeaveColumns({
    onView,
}: Viewable<EssLeaveRow>): ColumnDef<EssLeaveRow>[] {
    return [
        createTextColumn<EssLeaveRow>({
            accessorKey: 'request_number',
            label: essLabel('col_request_number', 'Request No.'),
            primary: true,
            mobile: 'title',
            description: (row) => row.leave_type_name,
            enableSorting: false,
        }),
        createDateColumn<EssLeaveRow>({
            accessorKey: 'start_date',
            label: essLabel('col_start_date', 'Start date'),
            mobile: 'detail',
            enableSorting: false,
        }),
        createDateColumn<EssLeaveRow>({
            accessorKey: 'end_date',
            label: essLabel('col_end_date', 'End date'),
            mobile: 'detail',
            enableSorting: false,
        }),
        createNumberColumn<EssLeaveRow>({
            accessorKey: 'total_days',
            label: essLabel('col_days', 'Days'),
            mobile: 'detail',
            enableSorting: false,
        }),
        createBadgeColumn<EssLeaveRow>({
            accessorKey: 'status',
            label: essLabel('col_status', 'Status'),
            mobile: 'badge',
            enableSorting: false,
        }),
        createActionsColumn<EssLeaveRow>({ onView }),
    ];
}

export type EssOvertimeRow = EssOvertimeRequest & {
    time_range: string;
    duration_label: string;
};

export function toEssOvertimeRow(item: EssOvertimeRequest): EssOvertimeRow {
    const hours = Math.floor(item.duration_minutes / 60);
    const minutes = item.duration_minutes % 60;

    return {
        ...item,
        time_range: `${item.start_time.slice(0, 5)} - ${item.end_time.slice(0, 5)}`,
        duration_label: `${hours}:${String(minutes).padStart(2, '0')}`,
    };
}

export function essOvertimeColumns({
    onView,
}: Viewable<EssOvertimeRow>): ColumnDef<EssOvertimeRow>[] {
    return [
        createTextColumn<EssOvertimeRow>({
            accessorKey: 'request_number',
            label: essLabel('col_request_number', 'Request No.'),
            primary: true,
            mobile: 'title',
            description: (row) => row.time_range,
            enableSorting: false,
        }),
        createDateColumn<EssOvertimeRow>({
            accessorKey: 'overtime_date',
            label: essLabel('col_date', 'Date'),
            mobile: 'detail',
            enableSorting: false,
        }),
        createTextColumn<EssOvertimeRow>({
            accessorKey: 'duration_label',
            label: essLabel('col_duration', 'Duration (h:mm)'),
            mobile: 'detail',
            enableSorting: false,
        }),
        createBadgeColumn<EssOvertimeRow>({
            accessorKey: 'status',
            label: essLabel('col_status', 'Status'),
            mobile: 'badge',
            enableSorting: false,
        }),
        createActionsColumn<EssOvertimeRow>({ onView }),
    ];
}

export type EssPayslipRow = EssPayslip & {
    period_label: string;
    document_number: string;
    run_status: string;
};

export function toEssPayslipRow(item: EssPayslip): EssPayslipRow {
    const periodDate = item.run
        ? new Date(item.run.period_year, item.run.period_month - 1, 1)
        : null;

    return {
        ...item,
        period_label: periodDate ? formatMonth(periodDate) : '-',
        document_number: item.run?.document_number ?? '-',
        run_status: item.run?.status ?? '',
    };
}

export function essPayslipColumns({
    onView,
}: Viewable<EssPayslipRow>): ColumnDef<EssPayslipRow>[] {
    return [
        createTextColumn<EssPayslipRow>({
            accessorKey: 'period_label',
            label: essLabel('col_period', 'Period'),
            primary: true,
            mobile: 'title',
            description: (row) => row.document_number,
            enableSorting: false,
        }),
        createCurrencyColumn<EssPayslipRow>({
            accessorKey: 'gross_income',
            label: essLabel('col_gross', 'Gross income'),
            mobile: 'detail',
            enableSorting: false,
        }),
        createCurrencyColumn<EssPayslipRow>({
            accessorKey: 'net_pay',
            label: essLabel('col_net_pay', 'Net pay'),
            mobile: 'amount',
            enableSorting: false,
        }),
        createBadgeColumn<EssPayslipRow>({
            accessorKey: 'run_status',
            label: essLabel('col_status', 'Status'),
            mobile: 'badge',
            enableSorting: false,
        }),
        createActionsColumn<EssPayslipRow>({ onView }),
    ];
}
