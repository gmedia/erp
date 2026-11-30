'use client';

import { ColumnDef } from '@tanstack/react-table';

import {
    createActionsColumn,
    createSelectColumn,
    createSortingHeader,
    createTextColumn,
} from '@/utils/columns';

import { type Warehouse } from '@/types/entity';

const renderBranchCell = ({ row }: { row: { original: Warehouse } }) => {
    const branch = row.original.branch;
    return <span>{branch?.name || '-'}</span>;
};

export const warehouseColumns: ColumnDef<Warehouse>[] = [
    createSelectColumn<Warehouse>(),
    createTextColumn<Warehouse>({
        accessorKey: 'code',
        label: { key: 'column.code', fallback: 'Code' },
        mobile: 'subtitle',
    }),
    createTextColumn<Warehouse>({
        accessorKey: 'name',
        label: { key: 'column.name', fallback: 'Name' },
        primary: true,
        mobile: 'title',
    }),
    {
        accessorKey: 'branch',
        meta: {
            mobile: 'detail',
            mobileLabel: { key: 'column.branch', fallback: 'Branch' },
        },
        ...createSortingHeader({ key: 'column.branch', fallback: 'Branch' }),
        cell: renderBranchCell,
    },
    createActionsColumn<Warehouse>(),
];
