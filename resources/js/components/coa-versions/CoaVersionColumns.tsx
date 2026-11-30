'use client';

import { type CoaVersion } from '@/types/coa-version';
import {
    createActionsColumn,
    createDateColumn,
    createSelectColumn,
    createSortingHeader,
    createStatusBadgeColumn,
    createTextColumn,
} from '@/utils/columns';
import { ColumnDef } from '@tanstack/react-table';

export const coaVersionColumns: ColumnDef<CoaVersion>[] = [
    createSelectColumn<CoaVersion>(),
    createTextColumn<CoaVersion>({
        accessorKey: 'name',
        label: { key: 'column.name', fallback: 'Name' },
        primary: true,
        mobile: 'title',
    }),
    {
        id: 'fiscal_year.name',
        accessorKey: 'fiscal_year.name',
        meta: {
            mobile: 'subtitle',
            mobileLabel: { key: 'column.fiscal_year', fallback: 'Fiscal Year' },
        },
        ...createSortingHeader({
            key: 'column.fiscal_year',
            fallback: 'Fiscal Year',
        }),
        cell: (info) => info.row.original.fiscal_year?.name || '-',
    },
    createStatusBadgeColumn<CoaVersion>({
        accessorKey: 'status',
        label: { key: 'column.status', fallback: 'Status' },
        mobile: 'badge',
    }),
    createDateColumn<CoaVersion>({
        accessorKey: 'created_at',
        label: { key: 'column.created_at', fallback: 'Created At' },
        mobile: 'detail',
    }),
    createActionsColumn<CoaVersion>(),
];
