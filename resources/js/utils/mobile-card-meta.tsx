'use client';

import type { TranslatableLabel } from '@/components/common/TranslatedText';
import { Badge } from '@/components/ui/badge';
import { formatStatusLabel, statusBadgeVariant } from '@/lib/status-badge';
import { ColumnDef } from '@tanstack/react-table';
import type { ReactNode } from 'react';

import {
    createActionsColumn,
    createEmailColumn,
    createPhoneColumn,
    createSelectColumn,
    createSortingHeader,
    createTextColumn,
} from '@/utils/columns';

/** Minimal shape shared by "party" rows (customers, suppliers). */
type PartyRow = {
    name: string;
    email: string;
    phone: string | null;
    status: string;
};

type PartyCell<T> = (props: { row: { original: T } }) => ReactNode;

type PartyColumnOptions<T> = {
    branch: { accessorKey: string; cell: PartyCell<T> };
    category: { accessorKey: string; cell: PartyCell<T> };
};

const BRANCH_LABEL: TranslatableLabel = {
    key: 'column.branch',
    fallback: 'Branch',
};
const CATEGORY_LABEL: TranslatableLabel = {
    key: 'column.category',
    fallback: 'Category',
};
const STATUS_LABEL: TranslatableLabel = {
    key: 'column.status',
    fallback: 'Status',
};

/**
 * Shared mobile-card column layout for "party" entities (name/email/phone,
 * branch, category, status). Callers only provide the branch/category accessor
 * keys and cell renderers, which differ per entity.
 */
export function createPartyColumns<T extends PartyRow>(
    options: PartyColumnOptions<T>,
): ColumnDef<T>[] {
    return [
        createSelectColumn<T>(),
        createTextColumn<T>({
            accessorKey: 'name',
            label: { key: 'column.name', fallback: 'Name' },
            primary: true,
            mobile: 'title',
        }),
        createEmailColumn<T>({
            accessorKey: 'email',
            label: { key: 'column.email', fallback: 'Email' },
            mobile: 'subtitle',
        }),
        createPhoneColumn<T>({
            accessorKey: 'phone',
            label: { key: 'column.phone', fallback: 'Phone' },
            mobile: 'hidden',
        }),
        {
            accessorKey: options.branch.accessorKey,
            meta: { mobile: 'detail', mobileLabel: BRANCH_LABEL },
            ...createSortingHeader(BRANCH_LABEL),
            cell: options.branch.cell,
        },
        {
            accessorKey: options.category.accessorKey,
            meta: { mobile: 'detail', mobileLabel: CATEGORY_LABEL },
            ...createSortingHeader(CATEGORY_LABEL),
            cell: options.category.cell,
        },
        {
            accessorKey: 'status',
            meta: { mobile: 'badge', mobileLabel: STATUS_LABEL },
            ...createSortingHeader(STATUS_LABEL),
            cell: ({ row }) => (
                <Badge variant={statusBadgeVariant(row.original.status)}>
                    {formatStatusLabel(row.original.status)}
                </Badge>
            ),
        },
        createActionsColumn<T>(),
    ];
}
