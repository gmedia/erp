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
    canApproveOvertime,
    canCancelOvertime,
    canDeleteOvertime,
    canEditOvertime,
    canRejectOvertime,
    canSubmitOvertime,
    type OvertimeRequestItem,
    shortTime,
} from './hr-overtime-helpers';

export type OvertimeRequestColumnActions = {
    onView: (item: OvertimeRequestItem) => void;
    onEdit: (item: OvertimeRequestItem) => void;
    onDelete: (item: OvertimeRequestItem) => void;
    onAction: (
        action: 'submit' | 'approve' | 'cancel',
        item: OvertimeRequestItem,
    ) => void;
    onReject: (item: OvertimeRequestItem) => void;
};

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
        {
            id: 'employee',
            accessorFn: (row) => row.employee?.name ?? '',
            header: () => (
                <LabelText
                    label={{
                        key: 'page.hr_overtime.column.employee',
                        fallback: 'Employee',
                    }}
                />
            ),
            meta: {
                headerLabel: {
                    key: 'page.hr_overtime.column.employee',
                    fallback: 'Employee',
                },
                mobileLabel: {
                    key: 'page.hr_overtime.column.employee',
                    fallback: 'Employee',
                },
                mobile: 'subtitle',
            },
            cell: ({ row }) => row.original.employee?.name ?? '-',
        },
        {
            id: 'branch',
            accessorFn: (row) => row.branch?.name ?? '',
            header: () => (
                <LabelText
                    label={{
                        key: 'page.hr_overtime.column.branch',
                        fallback: 'Branch',
                    }}
                />
            ),
            meta: {
                headerLabel: {
                    key: 'page.hr_overtime.column.branch',
                    fallback: 'Branch',
                },
                mobileLabel: {
                    key: 'page.hr_overtime.column.branch',
                    fallback: 'Branch',
                },
                mobile: 'detail',
            },
            cell: ({ row }) => row.original.branch?.name ?? '-',
        },
        createDateColumn<OvertimeRequestItem>({
            accessorKey: 'overtime_date',
            label: {
                key: 'page.hr_overtime.column.overtime_date',
                fallback: 'Date',
            },
            mobile: 'subtitle',
        }),
        {
            id: 'time_range',
            accessorFn: (row) => `${row.start_time}-${row.end_time}`,
            header: () => (
                <LabelText
                    label={{
                        key: 'page.hr_overtime.column.time_range',
                        fallback: 'Time',
                    }}
                />
            ),
            meta: {
                headerLabel: {
                    key: 'page.hr_overtime.column.time_range',
                    fallback: 'Time',
                },
                mobileLabel: {
                    key: 'page.hr_overtime.column.time_range',
                    fallback: 'Time',
                },
                mobile: 'detail',
            },
            cell: ({ row }) => (
                <span className="whitespace-nowrap tabular-nums">
                    {shortTime(row.original.start_time)} –{' '}
                    {shortTime(row.original.end_time)}
                    {row.original.is_overnight ? ' +1' : ''}
                </span>
            ),
        },
        {
            id: 'duration',
            accessorKey: 'duration_minutes',
            header: () => (
                <LabelText
                    label={{
                        key: 'page.hr_overtime.column.duration',
                        fallback: 'Duration',
                    }}
                />
            ),
            meta: {
                headerLabel: {
                    key: 'page.hr_overtime.column.duration',
                    fallback: 'Duration',
                },
                mobileLabel: {
                    key: 'page.hr_overtime.column.duration',
                    fallback: 'Duration',
                },
                mobile: 'detail',
            },
            cell: ({ row }) => (
                <span className="whitespace-nowrap tabular-nums">
                    {formatNumberByRegionalSettings(
                        row.original.duration_minutes / 60,
                        { minimumFractionDigits: 2 },
                    )}{' '}
                    <LabelText
                        label={{
                            key: 'page.hr_overtime.unit.hours',
                            fallback: 'h',
                        }}
                    />
                </span>
            ),
        },
        {
            id: 'multiplier_hours',
            accessorKey: 'multiplier_hours',
            header: () => (
                <LabelText
                    label={{
                        key: 'page.hr_overtime.column.multiplier_hours',
                        fallback: 'Multiplier Hours',
                    }}
                />
            ),
            meta: {
                headerLabel: {
                    key: 'page.hr_overtime.column.multiplier_hours',
                    fallback: 'Multiplier Hours',
                },
                mobileLabel: {
                    key: 'page.hr_overtime.column.multiplier_hours',
                    fallback: 'Multiplier Hours',
                },
                mobile: 'detail',
            },
            cell: ({ row }) => (
                <span className="font-medium whitespace-nowrap tabular-nums">
                    {formatNumberByRegionalSettings(
                        row.original.multiplier_hours,
                        { minimumFractionDigits: 2 },
                    )}
                </span>
            ),
        },
        {
            id: 'day_type',
            accessorKey: 'day_type',
            header: () => (
                <LabelText
                    label={{
                        key: 'page.hr_overtime.column.day_type',
                        fallback: 'Day Type',
                    }}
                />
            ),
            meta: {
                headerLabel: {
                    key: 'page.hr_overtime.column.day_type',
                    fallback: 'Day Type',
                },
                mobileLabel: {
                    key: 'page.hr_overtime.column.day_type',
                    fallback: 'Day Type',
                },
                mobile: 'detail',
            },
            cell: ({ row }) => (
                <HrOvertimeDayTypeBadge dayType={row.original.day_type} />
            ),
        },
        {
            id: 'status',
            accessorKey: 'status',
            header: () => (
                <LabelText
                    label={{
                        key: 'page.hr_overtime.column.status',
                        fallback: 'Status',
                    }}
                />
            ),
            meta: {
                headerLabel: {
                    key: 'page.hr_overtime.column.status',
                    fallback: 'Status',
                },
                mobileLabel: {
                    key: 'page.hr_overtime.column.status',
                    fallback: 'Status',
                },
                mobile: 'badge',
            },
            cell: ({ row }) => (
                <HrOvertimeStatusBadge status={row.original.status} />
            ),
        },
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

    const workflowItems = [
        canSubmitOvertime(item) ? (
            <DropdownMenuItem
                key="submit"
                onSelect={() => actions.onAction('submit', item)}
            >
                {t('page.hr_overtime.action.submit')}
            </DropdownMenuItem>
        ) : null,
        canApproveOvertime(item) ? (
            <DropdownMenuItem
                key="approve"
                onSelect={() => actions.onAction('approve', item)}
            >
                {t('page.hr_overtime.action.approve')}
            </DropdownMenuItem>
        ) : null,
        canRejectOvertime(item) ? (
            <DropdownMenuItem
                key="reject"
                className="text-destructive-foreground focus:text-destructive-foreground"
                onSelect={() => actions.onReject(item)}
            >
                {t('page.hr_overtime.action.reject')}
            </DropdownMenuItem>
        ) : null,
        canCancelOvertime(item) ? (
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
            onEdit={canEditOvertime(item) ? actions.onEdit : undefined}
            onDelete={canDeleteOvertime(item) ? actions.onDelete : undefined}
            extraItems={workflowItems}
        />
    );
}
