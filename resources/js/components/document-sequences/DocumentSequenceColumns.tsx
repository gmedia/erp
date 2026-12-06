'use client';

import { StatusBadgeLabel } from '@/components/common/StatusBadgeLabel';
import { LabelText } from '@/components/common/TranslatedText';
import {
    createActionsColumn,
    createOptionalRelationColumn,
    createSelectColumn,
    createTextColumn,
} from '@/utils/columns';
import { type ColumnDef } from '@tanstack/react-table';

export interface DocumentSequence {
    id: number;
    ulid?: string;
    company_id: number | null;
    branch_id: number | null;
    branch: { id: number; name: string } | null;
    document_type: string;
    prefix: string;
    format_pattern: string;
    period_key: string;
    reset_policy: 'yearly' | 'monthly' | 'never';
    padding: number;
    last_number: number;
    is_active: boolean;
    created_at: string;
    updated_at: string;
}

const RESET_POLICY_LABELS: Record<
    DocumentSequence['reset_policy'],
    { key: string; fallback: string }
> = {
    yearly: {
        key: 'form_fields.document_sequences.reset_yearly',
        fallback: 'Yearly',
    },
    monthly: {
        key: 'form_fields.document_sequences.reset_monthly',
        fallback: 'Monthly',
    },
    never: {
        key: 'form_fields.document_sequences.reset_never',
        fallback: 'Never',
    },
};

export const documentSequenceColumns: ColumnDef<DocumentSequence>[] = [
    createSelectColumn<DocumentSequence>(),
    createTextColumn<DocumentSequence>({
        accessorKey: 'document_type',
        label: { key: 'column.document_type', fallback: 'Document Type' },
        primary: true,
        mobile: 'title',
    }),
    createTextColumn<DocumentSequence>({
        accessorKey: 'format_pattern',
        label: { key: 'column.format_pattern', fallback: 'Format' },
        enableSorting: false,
        mobile: 'subtitle',
    }),
    createOptionalRelationColumn<DocumentSequence>({
        id: 'branch',
        label: { key: 'column.branch', fallback: 'Branch' },
        mobile: 'detail',
        relation: (row) => row.branch,
        wildcard: { key: 'filter.all_branches', fallback: 'All Branches' },
    }),
    {
        id: 'reset_policy',
        accessorFn: (row) => row.reset_policy,
        header: () => (
            <LabelText
                label={{ key: 'column.reset_policy', fallback: 'Reset' }}
            />
        ),
        meta: {
            headerLabel: { key: 'column.reset_policy', fallback: 'Reset' },
            mobile: 'detail',
            mobileLabel: { key: 'column.reset_policy', fallback: 'Reset' },
        },
        enableSorting: false,
        cell: ({ row }) => (
            <LabelText label={RESET_POLICY_LABELS[row.original.reset_policy]} />
        ),
    },
    {
        id: 'is_active',
        accessorFn: (row) => (row.is_active ? 'active' : 'inactive'),
        header: () => (
            <LabelText label={{ key: 'column.status', fallback: 'Status' }} />
        ),
        meta: {
            headerLabel: { key: 'column.status', fallback: 'Status' },
            mobile: 'badge',
            mobileLabel: { key: 'column.status', fallback: 'Status' },
        },
        enableSorting: false,
        cell: ({ row }) => (
            <StatusBadgeLabel
                status={row.original.is_active ? 'active' : 'inactive'}
            />
        ),
    },
    createActionsColumn<DocumentSequence>(),
];
