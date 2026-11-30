'use client';

import { Badge } from '@/components/ui/badge';
import { formatStatusLabel } from '@/lib/status-badge';
import { type AssetMaintenance } from '@/types/asset-maintenance';
import {
    createActionsColumn,
    createSelectColumn,
    createSortingHeader,
    createStatusBadgeColumn,
} from '@/utils/columns';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import { FORMAT_LOCALE } from '@/utils/formatters';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import { type ColumnDef } from '@tanstack/react-table';

export const assetMaintenanceColumns: ColumnDef<AssetMaintenance>[] = [
    createSelectColumn<AssetMaintenance>(),
    {
        accessorKey: 'asset',
        meta: {
            mobile: 'title',
            mobileLabel: { key: 'column.asset', fallback: 'Asset' },
        },
        ...createSortingHeader({ key: 'column.asset', fallback: 'Asset' }),
        cell: ({ row }) => {
            const asset = row.original.asset;
            if (!asset) return '-';
            return (
                <div className="flex flex-col">
                    <span className="font-medium">{asset.name || '-'}</span>
                    <span className="font-mono text-xs text-muted-foreground">
                        {asset.asset_code || '-'}
                    </span>
                </div>
            );
        },
    },
    {
        accessorKey: 'maintenance_type',
        meta: {
            mobile: 'detail',
            mobileLabel: { key: 'column.type', fallback: 'Type' },
        },
        ...createSortingHeader({ key: 'column.type', fallback: 'Type' }),
        cell: ({ row }) => (
            <Badge variant="outline">
                {formatStatusLabel(row.getValue('maintenance_type') as string)}
            </Badge>
        ),
    },
    createStatusBadgeColumn<AssetMaintenance>({
        accessorKey: 'status',
        label: { key: 'column.status', fallback: 'Status' },
        mobile: 'badge',
    }),
    {
        accessorKey: 'scheduled_at',
        meta: {
            mobile: 'detail',
            mobileLabel: { key: 'column.scheduled', fallback: 'Scheduled' },
        },
        ...createSortingHeader({
            key: 'column.scheduled',
            fallback: 'Scheduled',
        }),
        cell: ({ row }) => {
            const date = row.getValue('scheduled_at') as string | null;
            return formatDateByRegionalSettings(date);
        },
    },
    {
        accessorKey: 'performed_at',
        meta: {
            mobile: 'detail',
            mobileLabel: { key: 'column.performed', fallback: 'Performed' },
        },
        ...createSortingHeader({
            key: 'column.performed',
            fallback: 'Performed',
        }),
        cell: ({ row }) => {
            const date = row.getValue('performed_at') as string | null;
            return formatDateByRegionalSettings(date);
        },
    },
    {
        accessorKey: 'supplier',
        meta: {
            mobile: 'subtitle',
            mobileLabel: { key: 'column.supplier', fallback: 'Supplier' },
        },
        ...createSortingHeader({
            key: 'column.supplier',
            fallback: 'Supplier',
        }),
        cell: ({ row }) => row.original.supplier || '-',
    },
    {
        accessorKey: 'notes',
        meta: {
            mobile: 'hidden',
            mobileLabel: { key: 'column.notes', fallback: 'Notes' },
        },
        ...createSortingHeader({ key: 'column.notes', fallback: 'Notes' }),
        cell: ({ row }) => (
            <div className="max-w-[220px] truncate text-muted-foreground">
                {row.original.notes || '-'}
            </div>
        ),
    },
    {
        accessorKey: 'cost',
        meta: {
            mobile: 'amount',
            mobileLabel: { key: 'column.cost', fallback: 'Cost' },
        },
        ...createSortingHeader({ key: 'column.cost', fallback: 'Cost' }),
        cell: ({ row }) => {
            const cost = Number(row.original.cost);
            if (Number.isNaN(cost)) return '-';
            return formatCurrencyByRegionalSettings(cost, {
                locale: FORMAT_LOCALE,
                minimumFractionDigits: 0,
            });
        },
    },
    createActionsColumn<AssetMaintenance>(),
];
