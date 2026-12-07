'use client';

import { GenericActions } from '@/components/common/ActionsDropdown';
import { LabelText } from '@/components/common/TranslatedText';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { useTranslation } from '@/contexts/i18n-context';
import { createDateColumn, createTextColumn } from '@/utils/columns';
import { formatNumberByRegionalSettings } from '@/utils/number-format';
import type { ColumnDef } from '@tanstack/react-table';
import {
    HrOvertimeDayTypeBadge,
    HrOvertimeStatusBadge,
} from './HrOvertimeBadges';
import {
    createMetaColumn,
    type OvertimePermissions,
    type OvertimeRequestItem,
    resolveOvertimeActions,
    shortTime,
} from './hr-overtime-helpers';

export type OvertimeRequestColumnActions = OvertimePermissions & {
    onView: (item: OvertimeRequestItem) => void;
    onEdit: (item: OvertimeRequestItem) => void;
    onDelete: (item: OvertimeRequestItem) => void;
    onAction: (
        action: 'submit' | 'approve' | 'cancel',
        item: OvertimeRequestItem,
    ) => void;
    onReject: (item: OvertimeRequestItem) => void;
};

const HOURS_FORMAT = { minimumFractionDigits: 2 };

export function createOvertimeRequestColumns(
    actions: OvertimeRequestColumnActions,
): ColumnDef<OvertimeRequestItem>[] {
    return [
        createTextColumn<OvertimeRequestItem>({
            accessorKey: 'request_number',
            label: {
                key: 'page.hr_overtime.column.request_number',
                fallback: 'Request No.',
            },
            mobile: 'title',
            primary: true,
        }),
        createMetaColumn<OvertimeRequestItem>({
            id: 'employee',
            accessor: (row) => row.employee?.name ?? '',
            label: {
                key: 'page.hr_overtime.column.employee',
                fallback: 'Employee',
            },
            mobile: 'subtitle',
            cell: ({ row }) => row.original.employee?.name ?? '-',
        }),
        createMetaColumn<OvertimeRequestItem>({
            id: 'branch',
            accessor: (row) => row.branch?.name ?? '',
            label: {
                key: 'page.hr_overtime.column.branch',
                fallback: 'Branch',
            },
            mobile: 'detail',
            cell: ({ row }) => row.original.branch?.name ?? '-',
        }),
        createDateColumn<OvertimeRequestItem>({
            accessorKey: 'overtime_date',
            label: {
                key: 'page.hr_overtime.column.overtime_date',
                fallback: 'Date',
            },
            mobile: 'subtitle',
        }),
        createMetaColumn<OvertimeRequestItem>({
            id: 'time_range',
            accessor: (row) => `${row.start_time}-${row.end_time}`,
            label: {
                key: 'page.hr_overtime.column.time_range',
                fallback: 'Time',
            },
            mobile: 'detail',
            cell: ({ row }) => (
                <span className="whitespace-nowrap tabular-nums">
                    {shortTime(row.original.start_time)} –{' '}
                    {shortTime(row.original.end_time)}
                    {row.original.is_overnight ? ' +1' : ''}
                </span>
            ),
        }),
        createMetaColumn<OvertimeRequestItem>({
            id: 'duration',
            accessor: 'duration_minutes',
            label: {
                key: 'page.hr_overtime.column.duration',
                fallback: 'Duration',
            },
            mobile: 'detail',
            cell: ({ row }) => (
                <span className="whitespace-nowrap tabular-nums">
                    {formatNumberByRegionalSettings(
                        row.original.duration_minutes / 60,
                        HOURS_FORMAT,
                    )}{' '}
                    <LabelText
                        label={{
                            key: 'page.hr_overtime.unit.hours',
                            fallback: 'h',
                        }}
                    />
                </span>
            ),
        }),
        createMetaColumn<OvertimeRequestItem>({
            id: 'multiplier_hours',
            accessor: 'multiplier_hours',
            label: {
                key: 'page.hr_overtime.column.multiplier_hours',
                fallback: 'Multiplier Hours',
            },
            mobile: 'detail',
            cell: ({ row }) => (
                <span className="font-medium whitespace-nowrap tabular-nums">
                    {formatNumberByRegionalSettings(
                        row.original.multiplier_hours,
                        HOURS_FORMAT,
                    )}
                </span>
            ),
        }),
        createMetaColumn<OvertimeRequestItem>({
            id: 'day_type',
            accessor: 'day_type',
            label: {
                key: 'page.hr_overtime.column.day_type',
                fallback: 'Day Type',
            },
            mobile: 'detail',
            cell: ({ row }) => (
                <HrOvertimeDayTypeBadge dayType={row.original.day_type} />
            ),
        }),
        createMetaColumn<OvertimeRequestItem>({
            id: 'status',
            accessor: 'status',
            label: {
                key: 'page.hr_overtime.column.status',
                fallback: 'Status',
            },
            mobile: 'badge',
            cell: ({ row }) => (
                <HrOvertimeStatusBadge status={row.original.status} />
            ),
        }),
        {
            id: 'actions',
            enableHiding: false,
            size: 56,
            cell: ({ row }) => (
                <OvertimeRequestRowActions
                    item={row.original}
                    actions={actions}
                />
            ),
        },
    ];
}

function OvertimeRequestRowActions({
    item,
    actions,
}: Readonly<{
    item: OvertimeRequestItem;
    actions: OvertimeRequestColumnActions;
}>) {
    const { t } = useTranslation();
    const allowed = resolveOvertimeActions(item, actions);

    const workflowItems = [
        allowed.submit ? (
            <DropdownMenuItem
                key="submit"
                onSelect={() => actions.onAction('submit', item)}
            >
                {t('page.hr_overtime.action.submit')}
            </DropdownMenuItem>
        ) : null,
        allowed.approve ? (
            <DropdownMenuItem
                key="approve"
                onSelect={() => actions.onAction('approve', item)}
            >
                {t('page.hr_overtime.action.approve')}
            </DropdownMenuItem>
        ) : null,
        allowed.reject ? (
            <DropdownMenuItem
                key="reject"
                className="text-destructive-foreground focus:text-destructive-foreground"
                onSelect={() => actions.onReject(item)}
            >
                {t('page.hr_overtime.action.reject')}
            </DropdownMenuItem>
        ) : null,
        allowed.cancel ? (
            <DropdownMenuItem
                key="cancel"
                className="text-destructive-foreground focus:text-destructive-foreground"
                onSelect={() => actions.onAction('cancel', item)}
            >
                {t('page.hr_overtime.action.cancel')}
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
