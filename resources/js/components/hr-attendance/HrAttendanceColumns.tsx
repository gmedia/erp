'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { Badge } from '@/components/ui/badge';
import {
    type AttendanceRecordItem,
    type PublicHolidayItem,
    type WorkShiftItem,
} from '@/types/hr-attendance';
import {
    createActionsColumn,
    createActiveStatusColumn,
    createDateColumn,
    createNumberColumn,
    createTextColumn,
} from '@/utils/columns';
import { type ColumnDef } from '@tanstack/react-table';
import { AttendanceStatusBadge, YesNoBadge } from './HrAttendanceBadges';
import {
    formatMinutesAsClock,
    hrLabel,
    isoClockTime,
} from './hr-attendance-helpers';

const header = (key: string, fallback: string) =>
    function HrColumnHeader() {
        return <LabelText label={hrLabel(key, fallback)} />;
    };

const notLocked = (item: { is_locked_by_payroll: boolean }) =>
    !item.is_locked_by_payroll;

export const attendanceColumns: ColumnDef<AttendanceRecordItem>[] = [
    createDateColumn<AttendanceRecordItem>({
        accessorKey: 'attendance_date',
        label: hrLabel('column.date', 'Date'),
        mobile: 'subtitle',
    }),
    createTextColumn<AttendanceRecordItem>({
        accessorKey: 'employee_name',
        label: hrLabel('column.employee', 'Employee'),
        primary: true,
        mobile: 'title',
        description: (row) => row.employee_code ?? null,
    }),
    createTextColumn<AttendanceRecordItem>({
        accessorKey: 'branch_name',
        label: hrLabel('column.branch', 'Branch'),
        mobile: 'detail',
    }),
    createTextColumn<AttendanceRecordItem>({
        accessorKey: 'work_shift_name',
        label: hrLabel('column.shift', 'Shift'),
        mobile: 'detail',
    }),
    {
        id: 'clock',
        accessorFn: (row) => row.clock_in_at,
        header: header('column.clock', 'Clock in - out'),
        meta: {
            mobile: 'detail',
            mobileLabel: hrLabel('column.clock', 'Clock in - out'),
        },
        enableSorting: false,
        cell: ({ row }) => (
            <span className="tabular-nums">
                {isoClockTime(row.original.clock_in_at)} -{' '}
                {isoClockTime(row.original.clock_out_at)}
            </span>
        ),
    },
    createNumberColumn<AttendanceRecordItem>({
        accessorKey: 'late_minutes',
        label: hrLabel('column.late_minutes', 'Late (min)'),
        mobile: 'detail',
    }),
    {
        id: 'work_minutes',
        accessorKey: 'work_minutes',
        header: header('column.work_hours', 'Work hours'),
        meta: {
            numeric: true,
            mobile: 'detail',
            mobileLabel: hrLabel('column.work_hours', 'Work hours'),
        },
        enableSorting: false,
        cell: ({ row }) => (
            <div className="text-right tabular-nums">
                {formatMinutesAsClock(row.original.work_minutes)}
            </div>
        ),
    },
    {
        id: 'status',
        accessorKey: 'status',
        header: header('column.status', 'Status'),
        meta: {
            mobile: 'badge',
            mobileLabel: hrLabel('column.status', 'Status'),
        },
        enableSorting: false,
        cell: ({ row }) => (
            <AttendanceStatusBadge status={row.original.status} />
        ),
    },
    createActionsColumn<AttendanceRecordItem>({
        canEdit: notLocked,
        canDelete: notLocked,
    }),
];

export const workShiftColumns: ColumnDef<WorkShiftItem>[] = [
    createTextColumn<WorkShiftItem>({
        accessorKey: 'code',
        label: hrLabel('column.code', 'Code'),
        primary: true,
        mobile: 'title',
        description: (row) => row.name,
    }),
    createTextColumn<WorkShiftItem>({
        accessorKey: 'name',
        label: hrLabel('column.name', 'Name'),
        mobile: 'hidden',
    }),
    {
        id: 'time_range',
        accessorFn: (row) => row.start_time,
        header: header('column.time_range', 'Hours'),
        meta: {
            mobile: 'subtitle',
            mobileLabel: hrLabel('column.time_range', 'Hours'),
        },
        enableSorting: false,
        cell: ({ row }) => (
            <span className="tabular-nums">
                {row.original.start_time} - {row.original.end_time}
            </span>
        ),
    },
    createNumberColumn<WorkShiftItem>({
        accessorKey: 'late_grace_minutes',
        label: hrLabel('column.late_grace', 'Late tolerance (min)'),
        mobile: 'detail',
    }),
    {
        id: 'is_overnight',
        accessorKey: 'is_overnight',
        header: header('column.overnight', 'Overnight'),
        meta: {
            mobile: 'detail',
            mobileLabel: hrLabel('column.overnight', 'Overnight'),
        },
        enableSorting: false,
        cell: ({ row }) => (
            <YesNoBadge
                value={row.original.is_overnight}
                yesKey="overnight_yes"
                noKey="overnight_no"
                yesFallback="Overnight"
                noFallback="Same day"
            />
        ),
    },
    createActiveStatusColumn<WorkShiftItem>(),
    createActionsColumn<WorkShiftItem>(),
];

/**
 * Hari libur nasional (`branch_id` null) hanya boleh diubah/dihapus user lintas cabang;
 * user cabang akan menerima 404 dari backend, jadi tombolnya disembunyikan.
 */
export const buildPublicHolidayColumns = (
    canManageNational: boolean,
): ColumnDef<PublicHolidayItem>[] => [
    createDateColumn<PublicHolidayItem>({
        accessorKey: 'holiday_date',
        label: hrLabel('column.date', 'Date'),
        mobile: 'subtitle',
    }),
    createTextColumn<PublicHolidayItem>({
        accessorKey: 'name',
        label: hrLabel('column.name', 'Name'),
        primary: true,
        mobile: 'title',
    }),
    {
        id: 'scope',
        accessorFn: (row) => row.branch_name ?? '',
        header: header('column.scope', 'Scope'),
        meta: {
            mobile: 'detail',
            mobileLabel: hrLabel('column.scope', 'Scope'),
        },
        enableSorting: false,
        cell: ({ row }) =>
            row.original.is_national ? (
                <Badge variant="info">
                    <LabelText label={hrLabel('scope_national', 'National')} />
                </Badge>
            ) : (
                <span>{row.original.branch_name ?? '-'}</span>
            ),
    },
    {
        id: 'is_cuti_bersama',
        accessorKey: 'is_cuti_bersama',
        header: header('column.type', 'Type'),
        meta: {
            mobile: 'badge',
            mobileLabel: hrLabel('column.type', 'Type'),
        },
        enableSorting: false,
        cell: ({ row }) => (
            <YesNoBadge
                value={row.original.is_cuti_bersama}
                yesKey="type_joint_leave"
                noKey="type_holiday"
                yesFallback="Joint leave"
                noFallback="Public holiday"
            />
        ),
    },
    createActionsColumn<PublicHolidayItem>({
        canEdit: (row) => canManageNational || !row.is_national,
        canDelete: (row) => canManageNational || !row.is_national,
    }),
];
