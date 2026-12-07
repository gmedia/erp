'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { FxRevaluationStatusBadge } from '@/components/fx/FxStatusBadge';
import { formatIdr } from '@/components/fx/fx-helpers';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useTranslation } from '@/contexts/i18n-context';
import { createDateColumn, createTextColumn } from '@/utils/columns';
import { type ColumnDef } from '@tanstack/react-table';
import { MoreHorizontal } from 'lucide-react';

export interface FxRevaluation {
    id: number;
    ulid: string;
    revaluation_number: string;
    branch_id: number | null;
    branch: { id: number; name: string } | null;
    revaluation_date: string;
    reverse_date: string | null;
    auto_reverse: boolean;
    status: 'draft' | 'posted' | 'reversed';
    total_unrealized_gain: string;
    total_unrealized_loss: string;
    net_unrealized_fx: string;
    journal_entry_id: number | null;
    reversal_journal_entry_id: number | null;
    notes: string | null;
    lines?: FxRevaluationLine[];
}

export interface FxRevaluationLine {
    id?: number;
    source_type: string;
    source_id: number;
    document_number: string;
    partner_name: string | null;
    currency: string;
    open_foreign_amount: string;
    historical_rate: string;
    closing_rate: string;
    historical_base_amount: string;
    revalued_base_amount: string;
    unrealized_fx_gain_loss: string;
}

export type FxRevaluationColumnActions = {
    onView: (item: FxRevaluation) => void;
    onPost: (item: FxRevaluation) => void;
    onReverse: (item: FxRevaluation) => void;
    onDelete: (item: FxRevaluation) => void;
    canPost: (item: FxRevaluation) => boolean;
    canReverse: (item: FxRevaluation) => boolean;
    canDelete: (item: FxRevaluation) => boolean;
};

/** Menu aksi baris: Detail selalu, Posting/Balik/Hapus hanya bila status & izin cocok (guard di kolom). */
export function createFxRevaluationColumns(
    actions: FxRevaluationColumnActions,
): ColumnDef<FxRevaluation>[] {
    return [
        createTextColumn<FxRevaluation>({
            accessorKey: 'revaluation_number',
            label: { key: 'fx.column.revaluation_number', fallback: 'Number' },
            mobile: 'title',
        }),
        createDateColumn<FxRevaluation>({
            accessorKey: 'revaluation_date',
            label: {
                key: 'fx.column.revaluation_date',
                fallback: 'Revaluation Date',
            },
            mobile: 'subtitle',
        }),
        {
            id: 'status',
            accessorKey: 'status',
            header: () => (
                <LabelText
                    label={{ key: 'fx.column.status', fallback: 'Status' }}
                />
            ),
            meta: {
                headerLabel: { key: 'fx.column.status', fallback: 'Status' },
                mobileLabel: { key: 'fx.column.status', fallback: 'Status' },
                mobile: 'detail',
            },
            cell: ({ row }) => (
                <FxRevaluationStatusBadge status={row.original.status} />
            ),
        },
        {
            id: 'branch',
            accessorFn: (row) => row.branch?.name ?? '',
            header: () => (
                <LabelText
                    label={{ key: 'fx.column.branch', fallback: 'Branch' }}
                />
            ),
            meta: {
                headerLabel: { key: 'fx.column.branch', fallback: 'Branch' },
                mobileLabel: { key: 'fx.column.branch', fallback: 'Branch' },
                mobile: 'detail',
            },
            cell: ({ row }) =>
                row.original.branch?.name ?? (
                    <LabelText
                        label={{
                            key: 'fx.form.branch_global',
                            fallback: 'Global (all branches)',
                        }}
                    />
                ),
        },
        {
            id: 'total_unrealized_gain',
            accessorKey: 'total_unrealized_gain',
            header: () => (
                <LabelText
                    label={{
                        key: 'fx.column.gain',
                        fallback: 'Unrealized Gain',
                    }}
                />
            ),
            meta: {
                headerLabel: {
                    key: 'fx.column.gain',
                    fallback: 'Unrealized Gain',
                },
                mobileLabel: {
                    key: 'fx.column.gain',
                    fallback: 'Unrealized Gain',
                },
                mobile: 'detail',
            },
            cell: ({ row }) => (
                <span className="whitespace-nowrap tabular-nums">
                    {formatIdr(row.original.total_unrealized_gain)}
                </span>
            ),
        },
        {
            id: 'total_unrealized_loss',
            accessorKey: 'total_unrealized_loss',
            header: () => (
                <LabelText
                    label={{
                        key: 'fx.column.loss',
                        fallback: 'Unrealized Loss',
                    }}
                />
            ),
            meta: {
                headerLabel: {
                    key: 'fx.column.loss',
                    fallback: 'Unrealized Loss',
                },
                mobileLabel: {
                    key: 'fx.column.loss',
                    fallback: 'Unrealized Loss',
                },
                mobile: 'detail',
            },
            cell: ({ row }) => (
                <span className="whitespace-nowrap tabular-nums">
                    {formatIdr(row.original.total_unrealized_loss)}
                </span>
            ),
        },
        {
            id: 'net_unrealized_fx',
            accessorKey: 'net_unrealized_fx',
            header: () => (
                <LabelText
                    label={{ key: 'fx.column.net', fallback: 'Net Unrealized' }}
                />
            ),
            meta: {
                headerLabel: {
                    key: 'fx.column.net',
                    fallback: 'Net Unrealized',
                },
                mobileLabel: {
                    key: 'fx.column.net',
                    fallback: 'Net Unrealized',
                },
                mobile: 'detail',
            },
            cell: ({ row }) => (
                <span className="font-medium whitespace-nowrap tabular-nums">
                    {formatIdr(row.original.net_unrealized_fx)}
                </span>
            ),
        },
        {
            id: 'actions',
            enableHiding: false,
            size: 56,
            cell: ({ row }) => (
                <FxRevaluationRowActions
                    item={row.original}
                    actions={actions}
                />
            ),
        },
    ];
}

function FxRevaluationRowActions({
    item,
    actions,
}: Readonly<{ item: FxRevaluation; actions: FxRevaluationColumnActions }>) {
    const { t } = useTranslation();
    const items = [
        {
            key: 'view',
            label: { key: 'fx.action.view', fallback: 'View' },
            run: () => actions.onView(item),
            show: true,
            destructive: false,
        },
        {
            key: 'post',
            label: { key: 'fx.action.post', fallback: 'Post' },
            run: () => actions.onPost(item),
            show: actions.canPost(item),
            destructive: false,
        },
        {
            key: 'reverse',
            label: { key: 'fx.action.reverse', fallback: 'Reverse' },
            run: () => actions.onReverse(item),
            show: actions.canReverse(item),
            destructive: false,
        },
        {
            key: 'delete',
            label: { key: 'fx.action.delete', fallback: 'Delete' },
            run: () => actions.onDelete(item),
            show: actions.canDelete(item),
            destructive: true,
        },
    ].filter((entry) => entry.show);

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button
                    variant="ghost"
                    size="icon"
                    className="size-8 max-md:size-11"
                >
                    <MoreHorizontal className="size-4" />
                    <span className="sr-only">{t('common.actions')}</span>
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end">
                {items.map((entry) => (
                    <DropdownMenuItem
                        key={entry.key}
                        className={
                            entry.destructive
                                ? 'text-destructive-foreground focus:text-destructive-foreground'
                                : undefined
                        }
                        onClick={entry.run}
                    >
                        <LabelText label={entry.label} />
                    </DropdownMenuItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
