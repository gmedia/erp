'use client';

import { ColumnDef } from '@tanstack/react-table';

import { createPartyColumns } from '@/utils/mobile-card-meta';

import { Customer } from '@/types/entity';

/**
 * Cell renderer for branch column - handles both object and string values
 */
const renderBranchCell = ({ row }: { row: { original: Customer } }) => {
    const val = row.original.branch;
    return <div>{typeof val === 'object' ? val?.name : val}</div>;
};

/**
 * Cell renderer for category column - handles both object and string values
 */
const renderCategoryCell = ({ row }: { row: { original: Customer } }) => {
    const val = row.original.category;
    return <div>{typeof val === 'object' ? val?.name : val}</div>;
};

export const customerColumns: ColumnDef<Customer>[] = createPartyColumns<Customer>(
    {
        branch: { accessorKey: 'branch_id', cell: renderBranchCell },
        category: { accessorKey: 'category_id', cell: renderCategoryCell },
    },
);
