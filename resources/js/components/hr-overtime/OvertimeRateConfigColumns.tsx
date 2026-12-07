'use client';

import { GenericActions } from '@/components/common/ActionsDropdown';
import { LabelText } from '@/components/common/TranslatedText';
import { Badge } from '@/components/ui/badge';
import { createDateColumn } from '@/utils/columns';
import { formatNumberByRegionalSettings } from '@/utils/number-format';
import type { ColumnDef } from '@tanstack/react-table';
import { HrOvertimeDayTypeBadge } from './HrOvertimeBadges';
import type { OvertimeRateConfigItem } from './hr-overtime-helpers';

export type OvertimeRateConfigColumnActions = {
    onEdit: (item: OvertimeRateConfigItem) => void;
    onDelete: (item: OvertimeRateConfigItem) => void;
    canEdit: boolean;
    canDelete: boolean;
};

export function createOvertimeRateConfigColumns(
    actions: OvertimeRateConfigColumnActions,
): ColumnDef<OvertimeRateConfigItem>[] {
    return [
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
                mobile: 'title',
            },
            cell: ({ row }) => (
                <HrOvertimeDayTypeBadge dayType={row.original.day_type} />
            ),
        },
        {
            id: 'hour_tier',
            accessorKey: 'hour_tier_from',
            header: () => (
                <LabelText
                    label={{
                        key: 'page.hr_overtime.rate.hour_tier',
                        fallback: 'Hour Tier',
                    }}
                />
            ),
            meta: {
                headerLabel: {
                    key: 'page.hr_overtime.rate.hour_tier',
                    fallback: 'Hour Tier',
                },
                mobileLabel: {
                    key: 'page.hr_overtime.rate.hour_tier',
                    fallback: 'Hour Tier',
                },
                mobile: 'subtitle',
            },
            cell: ({ row }) => (
                <span className="whitespace-nowrap tabular-nums">
                    {row.original.hour_tier_from}
                    {row.original.hour_tier_to !== null
                        ? ` – ${row.original.hour_tier_to}`
                        : '+'}
                </span>
            ),
        },
        {
            id: 'multiplier',
            accessorKey: 'multiplier',
            header: () => (
                <LabelText
                    label={{
                        key: 'page.hr_overtime.rate.multiplier',
                        fallback: 'Multiplier',
                    }}
                />
            ),
            meta: {
                headerLabel: {
                    key: 'page.hr_overtime.rate.multiplier',
                    fallback: 'Multiplier',
                },
                mobileLabel: {
                    key: 'page.hr_overtime.rate.multiplier',
                    fallback: 'Multiplier',
                },
                mobile: 'detail',
            },
            cell: ({ row }) => (
                <span className="font-medium whitespace-nowrap tabular-nums">
                    {formatNumberByRegionalSettings(row.original.multiplier, {
                        minimumFractionDigits: 2,
                    })}
                </span>
            ),
        },
        {
            id: 'hourly_divisor',
            accessorKey: 'hourly_divisor',
            header: () => (
                <LabelText
                    label={{
                        key: 'page.hr_overtime.rate.hourly_divisor',
                        fallback: 'Hourly Divisor',
                    }}
                />
            ),
            meta: {
                headerLabel: {
                    key: 'page.hr_overtime.rate.hourly_divisor',
                    fallback: 'Hourly Divisor',
                },
                mobileLabel: {
                    key: 'page.hr_overtime.rate.hourly_divisor',
                    fallback: 'Hourly Divisor',
                },
                mobile: 'detail',
            },
            cell: ({ row }) => (
                <span className="tabular-nums">
                    {row.original.hourly_divisor}
                </span>
            ),
        },
        createDateColumn<OvertimeRateConfigItem>({
            accessorKey: 'effective_from',
            label: {
                key: 'page.hr_overtime.rate.effective_from',
                fallback: 'Effective From',
            },
            mobile: 'subtitle',
        }),
        {
            id: 'effective_to',
            accessorKey: 'effective_to',
            header: () => (
                <LabelText
                    label={{
                        key: 'page.hr_overtime.rate.effective_to',
                        fallback: 'Effective To',
                    }}
                />
            ),
            meta: {
                headerLabel: {
                    key: 'page.hr_overtime.rate.effective_to',
                    fallback: 'Effective To',
                },
                mobileLabel: {
                    key: 'page.hr_overtime.rate.effective_to',
                    fallback: 'Effective To',
                },
                mobile: 'detail',
            },
            cell: ({ row }) =>
                row.original.effective_to ?? (
                    <LabelText
                        label={{
                            key: 'page.hr_overtime.rate.open_ended',
                            fallback: 'Open-ended',
                        }}
                    />
                ),
        },
        {
            id: 'is_active',
            accessorKey: 'is_active',
            header: () => (
                <LabelText
                    label={{
                        key: 'page.hr_overtime.rate.is_active',
                        fallback: 'Active',
                    }}
                />
            ),
            meta: {
                headerLabel: {
                    key: 'page.hr_overtime.rate.is_active',
                    fallback: 'Active',
                },
                mobileLabel: {
                    key: 'page.hr_overtime.rate.is_active',
                    fallback: 'Active',
                },
                mobile: 'detail',
            },
            cell: ({ row }) => (
                <Badge variant={row.original.is_active ? 'success' : 'neutral'}>
                    <LabelText
                        label={{
                            key: row.original.is_active
                                ? 'page.hr_overtime.rate.active'
                                : 'page.hr_overtime.rate.inactive',
                            fallback: row.original.is_active
                                ? 'Active'
                                : 'Inactive',
                        }}
                    />
                </Badge>
            ),
        },
        {
            id: 'actions',
            enableHiding: false,
            size: 56,
            cell: ({ row }) => (
                <OvertimeRateConfigRowActions
                    item={row.original}
                    actions={actions}
                />
            ),
        },
    ];
}

function OvertimeRateConfigRowActions({
    item,
    actions,
}: Readonly<{
    item: OvertimeRateConfigItem;
    actions: OvertimeRateConfigColumnActions;
}>) {
    if (!actions.canEdit && !actions.canDelete) {
        return null;
    }

    return (
        <GenericActions
            item={item}
            onEdit={actions.canEdit ? actions.onEdit : undefined}
            onDelete={actions.canDelete ? actions.onDelete : undefined}
        />
    );
}
