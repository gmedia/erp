'use client';

import { type AccountMapping } from '@/types/account-mapping';
import {
    createActionsColumn,
    createBadgeColumn,
    createDateColumn,
    createSelectColumn,
    createSortingHeader,
} from '@/utils/columns';
import { ColumnDef } from '@tanstack/react-table';

function formatAccountLabel(
    account?: {
        coa_version?: { name: string } | null;
        code: string;
        name: string;
    } | null,
): string {
    if (!account) return '-';
    const version = account.coa_version?.name;
    const base = `${account.code} - ${account.name}`;
    return version ? `${version} • ${base}` : base;
}

export const accountMappingColumns: ColumnDef<AccountMapping>[] = [
    createSelectColumn<AccountMapping>(),
    {
        id: 'source',
        accessorKey: 'source_account_id', // Add accessorKey to satisfy sorting requirements if needed
        enableSorting: true,
        meta: {
            mobile: 'title',
            mobileLabel: {
                key: 'column.source_account',
                fallback: 'Source Account',
            },
        },
        ...createSortingHeader({
            key: 'column.source_account',
            fallback: 'Source Account',
        }),
        cell: ({ row }) => formatAccountLabel(row.original.source_account),
    },
    {
        id: 'target',
        accessorKey: 'target_account_id', // Add accessorKey to satisfy sorting requirements if needed
        enableSorting: true,
        meta: {
            mobile: 'subtitle',
            mobileLabel: {
                key: 'column.target_account',
                fallback: 'Target Account',
            },
        },
        ...createSortingHeader({
            key: 'column.target_account',
            fallback: 'Target Account',
        }),
        cell: ({ row }) => formatAccountLabel(row.original.target_account),
    },
    createBadgeColumn<AccountMapping>({
        accessorKey: 'type',
        label: { key: 'column.type', fallback: 'Type' },
        variantMap: {
            rename: 'outline',
            merge: 'info',
            split: 'warning',
        },
        mobile: 'badge',
    }),
    {
        id: 'notes',
        accessorKey: 'notes',
        meta: {
            mobile: 'detail',
            mobileLabel: { key: 'column.notes', fallback: 'Notes' },
        },
        ...createSortingHeader({ key: 'column.notes', fallback: 'Notes' }),
        cell: ({ row }) => {
            const notes = row.original.notes ?? '-';
            return (
                <div className="max-w-48 truncate" title={notes}>
                    {notes}
                </div>
            );
        },
    },
    createDateColumn<AccountMapping>({
        accessorKey: 'created_at',
        label: { key: 'column.created_at', fallback: 'Created At' },
        mobile: 'hidden',
    }),
    createActionsColumn<AccountMapping>(),
];
