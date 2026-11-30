'use client';

import { StatusBadgeLabel } from '@/components/common/StatusBadgeLabel';
import type { TranslatableLabel } from '@/components/common/TranslatedText';
import { Asset } from '@/types/asset';
import type { MobileColumnRole } from '@/types/table';
import {
    createActionsColumn,
    createCurrencyColumn,
    createDateColumn,
    createSelectColumn,
    createSortingHeader,
    createTextColumn,
} from '@/utils/columns';
import { FORMAT_LOCALE } from '@/utils/formatters';
import { ColumnDef } from '@tanstack/react-table';
import { Link } from 'react-router-dom';

const renderRelationCell =
    (key: keyof Asset) =>
    ({ row }: { row: { original: Asset } }) => {
        const val = row.original[key];
        const label =
            typeof val === 'object' && val !== null
                ? (val as { name: string }).name
                : (val as string | number | null);
        return <div>{label ?? '-'}</div>;
    };

const createAssetRelationColumn = (
    accessorKey:
        | 'category'
        | 'branch'
        | 'location'
        | 'department'
        | 'employee'
        | 'supplier',
    label: TranslatableLabel,
    mobile: MobileColumnRole = 'hidden',
): ColumnDef<Asset> => ({
    accessorKey,
    meta: { mobile, mobileLabel: label },
    ...createSortingHeader(label),
    cell: renderRelationCell(accessorKey),
});

const renderStatusCell = ({ row }: { row: { original: Asset } }) => (
    <StatusBadgeLabel status={row.original.status} />
);

export const assetColumns: ColumnDef<Asset>[] = [
    createSelectColumn<Asset>(),
    createTextColumn<Asset>({
        accessorKey: 'asset_code',
        label: { key: 'column.code', fallback: 'Code' },
        mobile: 'subtitle',
    }),
    {
        accessorKey: 'name',
        meta: {
            mobile: 'title',
            mobileLabel: { key: 'column.name', fallback: 'Name' },
        },
        ...createSortingHeader({ key: 'column.name', fallback: 'Name' }),
        cell: ({ row }) => {
            const meta = row.original.model?.model_name ?? '';

            return (
                <div className="max-w-56 min-w-0">
                    <Link
                        to={`/assets/${row.original.ulid}`}
                        className="block truncate font-medium text-primary hover:underline"
                    >
                        {row.original.name}
                    </Link>
                    {meta ? (
                        <div className="truncate text-xs text-muted-foreground">
                            {meta}
                        </div>
                    ) : null}
                </div>
            );
        },
    },
    createAssetRelationColumn(
        'category',
        {
            key: 'column.category',
            fallback: 'Category',
        },
        'detail',
    ),
    createAssetRelationColumn('branch', {
        key: 'column.branch',
        fallback: 'Branch',
    }),
    createAssetRelationColumn('location', {
        key: 'column.location',
        fallback: 'Location',
    }),
    createAssetRelationColumn('department', {
        key: 'column.department',
        fallback: 'Department',
    }),
    createAssetRelationColumn(
        'employee',
        {
            key: 'column.employee',
            fallback: 'Employee',
        },
        'detail',
    ),
    createAssetRelationColumn('supplier', {
        key: 'column.supplier',
        fallback: 'Supplier',
    }),
    {
        accessorKey: 'status',
        meta: {
            mobile: 'badge',
            mobileLabel: { key: 'column.status', fallback: 'Status' },
        },
        ...createSortingHeader({ key: 'column.status', fallback: 'Status' }),
        cell: renderStatusCell,
    },
    createCurrencyColumn<Asset>({
        accessorKey: 'purchase_cost',
        label: { key: 'column.purchase_cost', fallback: 'Cost' },
        locale: FORMAT_LOCALE,
        minimumFractionDigits: 0,
        mobile: 'amount',
    }),
    createDateColumn<Asset>({
        accessorKey: 'purchase_date',
        label: { key: 'column.purchase_date', fallback: 'Purchase Date' },
        mobile: 'detail',
    }),
    createActionsColumn<Asset>({
        viewPath: (asset) => `/assets/${asset.ulid}`,
    }),
];
