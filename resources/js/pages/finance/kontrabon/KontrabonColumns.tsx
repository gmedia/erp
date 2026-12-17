'use client';

import {
    LabelText,
    type TranslatableLabel,
} from '@/components/common/TranslatedText';
import { formatCurrency, formatDate } from '@/utils/formatters';
import type { ColumnDef } from '@tanstack/react-table';
import {
    KontrabonDirectionBadge,
    KontrabonStatusBadge,
} from './KontrabonBadges';
import {
    kontrabonCounterparty,
    kontrabonDocumentDate,
    kontrabonTotalAmount,
    type Kontrabon,
} from './kontrabon-helpers';

const label = (key: string, fallback: string): TranslatableLabel => ({
    key,
    fallback,
});

export function createKontrabonColumns(): ColumnDef<Kontrabon>[] {
    const documentNumberLabel = label(
        'page.kontrabon.column.document_number',
        'Document No.',
    );
    const counterpartyLabel = label(
        'page.kontrabon.column.counterparty',
        'Counterparty',
    );
    const directionLabel = label(
        'page.kontrabon.column.direction',
        'Direction',
    );
    const documentDateLabel = label(
        'page.kontrabon.column.document_date',
        'Document Date',
    );
    const agreedDueDateLabel = label(
        'page.kontrabon.column.agreed_due_date',
        'Agreed Due Date',
    );
    const itemCountLabel = label(
        'page.kontrabon.column.item_count',
        'Invoices / Bills',
    );
    const totalAmountLabel = label(
        'page.kontrabon.column.total_amount',
        'Total Amount',
    );
    const statusLabel = label('page.kontrabon.column.status', 'Status');

    return [
        {
            id: 'document_number',
            accessorKey: 'kontrabon_number',
            header: () => <LabelText label={documentNumberLabel} />,
            meta: {
                headerLabel: documentNumberLabel,
                mobileLabel: documentNumberLabel,
                mobile: 'title',
                identity: true,
            },
            cell: ({ row }) => (
                <div className="max-w-56 min-w-0">
                    <div
                        className="truncate font-medium text-foreground"
                        title={row.original.kontrabon_number}
                    >
                        {row.original.kontrabon_number}
                    </div>
                    {row.original.reference_number ? (
                        <div className="truncate text-xs text-muted-foreground">
                            {row.original.reference_number}
                        </div>
                    ) : null}
                </div>
            ),
        },
        {
            id: 'counterparty',
            accessorFn: (row) => kontrabonCounterparty(row),
            header: () => <LabelText label={counterpartyLabel} />,
            meta: {
                headerLabel: counterpartyLabel,
                mobileLabel: counterpartyLabel,
                mobile: 'subtitle',
            },
            cell: ({ row }) => (
                <span className="flex max-w-56 min-w-0 flex-col max-md:max-w-none">
                    <span className="truncate">
                        {kontrabonCounterparty(row.original)}
                    </span>
                    {row.original.branch?.name ? (
                        <span className="truncate text-xs text-muted-foreground">
                            {row.original.branch.name}
                        </span>
                    ) : null}
                </span>
            ),
        },
        {
            id: 'direction',
            accessorKey: 'type',
            header: () => <LabelText label={directionLabel} />,
            meta: {
                headerLabel: directionLabel,
                mobileLabel: directionLabel,
                mobile: 'badge',
            },
            cell: ({ row }) => (
                <KontrabonDirectionBadge direction={row.original.type} />
            ),
        },
        {
            id: 'document_date',
            accessorFn: (row) => kontrabonDocumentDate(row),
            header: () => <LabelText label={documentDateLabel} />,
            meta: {
                headerLabel: documentDateLabel,
                mobileLabel: documentDateLabel,
                mobile: 'detail',
            },
            cell: ({ row }) => (
                <span className="text-xs whitespace-nowrap">
                    {formatDate(kontrabonDocumentDate(row.original), {
                        fallback: '—',
                    })}
                </span>
            ),
        },
        {
            id: 'agreed_due_date',
            accessorKey: 'agreed_due_date',
            header: () => <LabelText label={agreedDueDateLabel} />,
            meta: {
                headerLabel: agreedDueDateLabel,
                mobileLabel: agreedDueDateLabel,
                mobile: 'detail',
            },
            cell: ({ row }) => (
                <span className="text-xs whitespace-nowrap">
                    {formatDate(row.original.agreed_due_date, {
                        fallback: '—',
                    })}
                </span>
            ),
        },
        {
            id: 'item_count',
            accessorFn: (row) => row.items_count ?? row.items.length,
            header: () => (
                <div className="text-right">
                    <LabelText label={itemCountLabel} />
                </div>
            ),
            meta: {
                headerLabel: itemCountLabel,
                mobileLabel: itemCountLabel,
                mobile: 'detail',
                numeric: true,
                align: 'right',
            },
            cell: ({ row }) => (
                <div className="text-right text-sm tabular-nums">
                    {row.original.items_count ?? row.original.items.length}
                </div>
            ),
        },
        {
            id: 'total_amount',
            accessorFn: (row) => kontrabonTotalAmount(row),
            header: () => (
                <div className="text-right">
                    <LabelText label={totalAmountLabel} />
                </div>
            ),
            meta: {
                headerLabel: totalAmountLabel,
                mobileLabel: totalAmountLabel,
                mobile: 'amount',
                numeric: true,
                align: 'right',
            },
            cell: ({ row }) => (
                <div className="text-right font-medium whitespace-nowrap tabular-nums">
                    {formatCurrency(kontrabonTotalAmount(row.original))}
                </div>
            ),
        },
        {
            id: 'status',
            accessorKey: 'status',
            header: () => <LabelText label={statusLabel} />,
            meta: {
                headerLabel: statusLabel,
                mobileLabel: statusLabel,
                mobile: 'badge',
            },
            cell: ({ row }) => (
                <KontrabonStatusBadge status={row.original.status} />
            ),
        },
        {
            id: 'actions',
            enableHiding: false,
            size: 56,
        },
    ];
}
