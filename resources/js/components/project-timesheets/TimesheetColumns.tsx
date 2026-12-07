'use client';

import { GenericActions } from '@/components/common/ActionsDropdown';
import { createMetaColumn } from '@/components/hr-overtime/hr-overtime-helpers';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { useTranslation } from '@/contexts/i18n-context';
import { createDateColumn, createTextColumn } from '@/utils/columns';
import { formatNumberByRegionalSettings } from '@/utils/number-format';
import type { ColumnDef } from '@tanstack/react-table';
import { TimesheetStatusBadge } from './TimesheetBadges';
import {
    resolveTimesheetActions,
    type TimesheetPermissions,
    type TimesheetViewer,
} from './timesheet-actions';
import type { TimesheetItem, TimesheetScope } from './timesheet-types';

export interface TimesheetColumnActions {
    scope: TimesheetScope;
    permissions: TimesheetPermissions;
    viewer: TimesheetViewer;
    onView: (item: TimesheetItem) => void;
    onEdit: (item: TimesheetItem) => void;
    onDelete: (item: TimesheetItem) => void;
    onSubmit: (item: TimesheetItem) => void;
    onApprove: (item: TimesheetItem) => void;
    onReject: (item: TimesheetItem) => void;
}

const HOURS_FORMAT = { minimumFractionDigits: 2 };

function Hours({ value }: Readonly<{ value: string }>) {
    return (
        <span className="whitespace-nowrap tabular-nums">
            {formatNumberByRegionalSettings(value, HOURS_FORMAT)}
        </span>
    );
}

function TimesheetRowActions({
    item,
    actions,
}: Readonly<{ item: TimesheetItem; actions: TimesheetColumnActions }>) {
    const { t } = useTranslation();
    const allowed = resolveTimesheetActions(
        item,
        actions.permissions,
        actions.viewer,
    );

    const workflowItems = [
        allowed.submit ? (
            <DropdownMenuItem
                key="submit"
                onSelect={() => actions.onSubmit(item)}
            >
                {t('page.project_timesheets.action.submit')}
            </DropdownMenuItem>
        ) : null,
        allowed.approve ? (
            <DropdownMenuItem
                key="approve"
                onSelect={() => actions.onApprove(item)}
            >
                {t('page.project_timesheets.action.approve')}
            </DropdownMenuItem>
        ) : null,
        allowed.reject ? (
            <DropdownMenuItem
                key="reject"
                className="text-destructive-foreground focus:text-destructive-foreground"
                onSelect={() => actions.onReject(item)}
            >
                {t('page.project_timesheets.action.reject')}
            </DropdownMenuItem>
        ) : null,
    ].filter((node) => node !== null);

    return (
        <GenericActions
            item={item}
            onView={actions.onView}
            onEdit={allowed.edit ? actions.onEdit : undefined}
            onDelete={allowed.delete ? actions.onDelete : undefined}
            extraItems={workflowItems}
        />
    );
}

export function createTimesheetColumns(
    actions: TimesheetColumnActions,
): ColumnDef<TimesheetItem>[] {
    const isAdmin = actions.scope === 'admin';

    return [
        createTextColumn<TimesheetItem>({
            accessorKey: 'timesheet_number',
            label: {
                key: 'page.project_timesheets.column.timesheet_number',
                fallback: 'Timesheet No.',
            },
            mobile: 'title',
            primary: true,
        }),
        ...(isAdmin
            ? [
                  createMetaColumn<TimesheetItem>({
                      id: 'employee',
                      accessor: (row) => row.employee?.name ?? '',
                      label: {
                          key: 'page.project_timesheets.column.employee',
                          fallback: 'Employee',
                      },
                      mobile: 'subtitle',
                      cell: ({ row }) => row.original.employee?.name ?? '-',
                  }),
                  createMetaColumn<TimesheetItem>({
                      id: 'branch',
                      accessor: (row) => row.branch?.name ?? '',
                      label: {
                          key: 'page.project_timesheets.column.branch',
                          fallback: 'Branch',
                      },
                      mobile: 'detail',
                      cell: ({ row }) => row.original.branch?.name ?? '-',
                  }),
              ]
            : []),
        createDateColumn<TimesheetItem>({
            accessorKey: 'week_start_date',
            label: {
                key: 'page.project_timesheets.column.week',
                fallback: 'Week',
            },
            mobile: 'subtitle',
        }),
        createMetaColumn<TimesheetItem>({
            id: 'total_hours',
            accessor: 'total_hours',
            label: {
                key: 'page.project_timesheets.column.total_hours',
                fallback: 'Total Hours',
            },
            mobile: 'amount',
            cell: ({ row }) => <Hours value={row.original.total_hours} />,
        }),
        createMetaColumn<TimesheetItem>({
            id: 'billable_hours',
            accessor: 'total_billable_hours',
            label: {
                key: 'page.project_timesheets.column.billable_hours',
                fallback: 'Billable Hours',
            },
            mobile: 'detail',
            cell: ({ row }) => (
                <Hours value={row.original.total_billable_hours} />
            ),
        }),
        createMetaColumn<TimesheetItem>({
            id: 'warnings',
            accessor: (row) => row.attendance_warnings.length,
            label: {
                key: 'page.project_timesheets.column.attendance',
                fallback: 'Attendance',
            },
            mobile: 'detail',
            cell: ({ row }) => <AttendanceCell item={row.original} />,
        }),
        createMetaColumn<TimesheetItem>({
            id: 'status',
            accessor: 'status',
            label: {
                key: 'page.project_timesheets.column.status',
                fallback: 'Status',
            },
            mobile: 'badge',
            cell: ({ row }) => (
                <TimesheetStatusBadge status={row.original.status} />
            ),
        }),
        {
            id: 'actions',
            enableHiding: false,
            size: 56,
            cell: ({ row }) => (
                <TimesheetRowActions item={row.original} actions={actions} />
            ),
        },
    ];
}

function AttendanceCell({ item }: Readonly<{ item: TimesheetItem }>) {
    const { t } = useTranslation();
    const count = item.attendance_warnings.length;

    return count === 0 ? (
        <span className="text-muted-foreground">
            {t('page.project_timesheets.attendance.ok')}
        </span>
    ) : (
        <span className="text-warning">
            {t('page.project_timesheets.attendance.warnings', {
                count: String(count),
            })}
        </span>
    );
}
