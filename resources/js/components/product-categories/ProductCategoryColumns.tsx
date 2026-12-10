'use client';

import {
    createActionsColumn,
    createDateColumn,
    createSelectColumn,
    createTextColumn,
} from '@/utils/columns';
import { ColumnDef } from '@tanstack/react-table';

export interface ProductCategory {
    id: number;
    ulid?: string;
    name: string;
    description: string | null;
    created_at: string;
    updated_at: string;
}

export const productCategoryColumns: ColumnDef<ProductCategory>[] = [
    createSelectColumn<ProductCategory>(),
    createTextColumn<ProductCategory>({
        accessorKey: 'name',
        label: { key: 'column.name', fallback: 'Name' },
        primary: true,
        mobile: 'title',
    }),
    createTextColumn<ProductCategory>({
        accessorKey: 'description',
        label: { key: 'column.description', fallback: 'Description' },
        enableSorting: false,
        mobile: 'subtitle',
    }),
    createDateColumn<ProductCategory>({
        accessorKey: 'created_at',
        label: { key: 'column.created_at', fallback: 'Created At' },
        mobile: 'hidden',
    }),
    createDateColumn<ProductCategory>({
        accessorKey: 'updated_at',
        label: { key: 'column.updated_at', fallback: 'Updated At' },
        mobile: 'hidden',
    }),
    createActionsColumn<ProductCategory>(),
];
