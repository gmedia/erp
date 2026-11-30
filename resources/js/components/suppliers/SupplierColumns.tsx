'use client';

import { ColumnDef } from '@tanstack/react-table';

import { createPartyColumns } from '@/utils/mobile-card-meta';

import { Badge } from '@/components/ui/badge';
import { Supplier } from '@/types/entity';

/**
 * Cell renderer for branch column
 */
const renderBranchCell = ({ row }: { row: { original: Supplier } }) => {
    const val = row.original.branch;
    return <div>{val ? val.name : '-'}</div>;
};

/**
 * Cell renderer for category column
 */
const renderCategoryCell = ({ row }: { row: { original: Supplier } }) => {
    const category = row.original.category;
    return <Badge variant="outline">{category?.name || '-'}</Badge>;
};

export const supplierColumns: ColumnDef<Supplier>[] = createPartyColumns<Supplier>(
    {
        branch: { accessorKey: 'branch', cell: renderBranchCell },
        category: { accessorKey: 'category', cell: renderCategoryCell },
    },
);
