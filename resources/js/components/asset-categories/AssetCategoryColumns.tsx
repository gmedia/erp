'use client';

import { AssetCategory } from '@/types/asset-category';
import {
    createActionsColumn,
    createDateColumn,
    createNumberColumn,
    createSelectColumn,
    createTextColumn,
} from '@/utils/columns';
import { ColumnDef } from '@tanstack/react-table';

export const assetCategoryColumns: ColumnDef<AssetCategory>[] = [
    createSelectColumn<AssetCategory>(),
    createTextColumn<AssetCategory>({
        accessorKey: 'code',
        label: { key: 'column.code', fallback: 'Code' },
        mobile: 'subtitle',
    }),
    createTextColumn<AssetCategory>({
        accessorKey: 'name',
        label: { key: 'column.name', fallback: 'Name' },
        primary: true,
        mobile: 'title',
    }),
    createNumberColumn<AssetCategory>({
        accessorKey: 'useful_life_months_default',
        label: {
            key: 'column.default_useful_life_months',
            fallback: 'Default Useful Life (Months)',
        },
        className: 'text-right tabular-nums',
        mobile: 'detail',
    }),
    createDateColumn<AssetCategory>({
        accessorKey: 'created_at',
        label: { key: 'column.created_at', fallback: 'Created At' },
        mobile: 'hidden',
    }),
    createDateColumn<AssetCategory>({
        accessorKey: 'updated_at',
        label: { key: 'column.updated_at', fallback: 'Updated At' },
        mobile: 'hidden',
    }),
    createActionsColumn<AssetCategory>(),
];
