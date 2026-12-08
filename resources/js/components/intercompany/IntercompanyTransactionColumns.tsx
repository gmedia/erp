'use client';

import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import { createDateColumn, createTextColumn } from '@/utils/columns';
import { FORMAT_LOCALE } from '@/utils/formatters';
import { createMetaColumn } from '@/utils/meta-column';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import type { ColumnDef } from '@tanstack/react-table';
import type * as React from 'react';
import { Link } from 'react-router-dom';
import {
    IntercompanyStatusBadge,
    IntercompanyTypeBadge,
} from './IntercompanyBadges';
import {
    journalSearchUrl,
    resolveIntercompanyActions,
    type IntercompanyPermissions,
    type IntercompanyTransactionItem,
    type IntercompanyWorkflowAction,
} from './intercompany-helpers';

export type IntercompanyColumnActions = IntercompanyPermissions & {
    onEdit: (item: IntercompanyTransactionItem) => void;
    onDelete: (item: IntercompanyTransactionItem) => void;
    onAction: (
        action: IntercompanyWorkflowAction,
        item: IntercompanyTransactionItem,
    ) => void;
    onReverse: (item: IntercompanyTransactionItem) => void;
};

export function createIntercompanyTransactionColumns(): ColumnDef<IntercompanyTransactionItem>[] {
    return [
        createTextColumn<IntercompanyTransactionItem>({
            accessorKey: 'transaction_number',
            label: {
                key: 'page.intercompany.column.transaction_number',
                fallback: 'Transaction No.',
            },
            mobile: 'title',
            primary: true,
        }),
        createMetaColumn<IntercompanyTransactionItem>({
            id: 'parties',
            accessor: (row) =>
                `${row.source_company.name} ${row.target_company.name}`,
            label: {
                key: 'page.intercompany.column.parties',
                fallback: 'Source → Target',
            },
            mobile: 'subtitle',
            cell: ({ row }) => (
                <span className="flex max-w-[15rem] min-w-0 flex-col max-md:max-w-none">
                    <span className="truncate">
                        {row.original.source_company.name}
                    </span>
                    <span className="truncate text-muted-foreground">
                        → {row.original.target_company.name}
                    </span>
                </span>
            ),
        }),
        createMetaColumn<IntercompanyTransactionItem>({
            id: 'transaction_type',
            accessor: 'transaction_type',
            label: {
                key: 'page.intercompany.column.type',
                fallback: 'Type',
            },
            mobile: 'detail',
            cell: ({ row }) => (
                <IntercompanyTypeBadge type={row.original.transaction_type} />
            ),
        }),
        createDateColumn<IntercompanyTransactionItem>({
            accessorKey: 'transaction_date',
            label: {
                key: 'page.intercompany.column.date',
                fallback: 'Date',
            },
            mobile: 'detail',
        }),
        createMetaColumn<IntercompanyTransactionItem>({
            id: 'amount',
            accessor: 'amount',
            label: {
                key: 'page.intercompany.column.amount',
                fallback: 'Amount',
            },
            mobile: 'amount',
            cell: ({ row }) => (
                <span className="font-medium whitespace-nowrap tabular-nums">
                    {formatCurrencyByRegionalSettings(row.original.amount, {
                        locale: FORMAT_LOCALE,
                        currency: row.original.currency.code,
                        minimumFractionDigits: 0,
                        maximumFractionDigits: 2,
                    })}
                </span>
            ),
        }),
        createMetaColumn<IntercompanyTransactionItem>({
            id: 'journals',
            accessor: (row) =>
                [
                    row.source_journal_entry,
                    row.target_journal_entry,
                    row.source_reversal_journal_entry,
                    row.target_reversal_journal_entry,
                ]
                    .map((journal) => journal?.entry_number ?? '')
                    .join(' '),
            label: {
                key: 'page.intercompany.column.journals',
                fallback: 'Paired Journals',
            },
            mobile: 'detail',
            cell: ({ row }) => <PairedJournalLinks item={row.original} />,
        }),
        createMetaColumn<IntercompanyTransactionItem>({
            id: 'status',
            accessor: 'status',
            label: {
                key: 'page.intercompany.column.status',
                fallback: 'Status',
            },
            mobile: 'badge',
            cell: ({ row }) => (
                <IntercompanyStatusBadge status={row.original.status} />
            ),
        }),
        // Sel aksi dibangun oleh DataTable dari `onEdit`/`onDelete`/`getExtraActionItems` agar
        // menu desktop dan kartu ponsel (< 768px) identik.
        { id: 'actions', enableHiding: false, size: 56 },
    ];
}

/** Satu nomor jurnal: tautan `<Link>` bila punya izin jurnal, `<span>` polos bila tidak. */
function JournalNumber({
    entryNumber,
    canOpen,
    testId,
}: Readonly<{ entryNumber: string; canOpen: boolean; testId: string }>) {
    if (!canOpen) {
        return <span data-testid={testId}>{entryNumber}</span>;
    }

    return (
        <Link
            to={journalSearchUrl(entryNumber)}
            className="text-primary underline"
            data-testid={testId}
        >
            {entryNumber}
        </Link>
    );
}

/**
 * Tautan ke jurnal cermin (sumber/target) dan, pada transaksi `reversed`, jurnal pembaliknya:
 * `/journal-entries?search=<nomor jurnal>` (Rule 10).
 */
function PairedJournalLinks({
    item,
}: Readonly<{ item: IntercompanyTransactionItem }>) {
    const { can } = usePermissions();
    const { t } = useTranslation();
    const canOpenJournal = can('journal_entry');
    const journals = [
        { journal: item.source_journal_entry, testId: 'source-journal-link' },
        { journal: item.target_journal_entry, testId: 'target-journal-link' },
    ];
    const reversals = [
        {
            journal: item.source_reversal_journal_entry,
            testId: 'source-reversal-journal-link',
            label: t('page.intercompany.journal.source_reversal'),
        },
        {
            journal: item.target_reversal_journal_entry,
            testId: 'target-reversal-journal-link',
            label: t('page.intercompany.journal.target_reversal'),
        },
    ];

    if (
        journals.every(({ journal }) => !journal) &&
        reversals.every(({ journal }) => !journal)
    ) {
        return <span className="text-muted-foreground">-</span>;
    }

    return (
        <span className="flex flex-col gap-0.5">
            {journals.map(({ journal, testId }) =>
                journal ? (
                    <JournalNumber
                        key={testId}
                        entryNumber={journal.entry_number}
                        canOpen={canOpenJournal}
                        testId={`intercompany-${testId}`}
                    />
                ) : null,
            )}
            {reversals.map(({ journal, testId, label }) =>
                journal ? (
                    <span key={testId} className="flex flex-wrap gap-1">
                        <span className="text-muted-foreground">{label}</span>
                        <JournalNumber
                            entryNumber={journal.entry_number}
                            canOpen={canOpenJournal}
                            testId={`intercompany-${testId}`}
                        />
                    </span>
                ) : null,
            )}
        </span>
    );
}

/** Item menu workflow per baris (Ajukan/Setujui/Posting/Balik/Batalkan) sesuai status + izin. */
export function createIntercompanyWorkflowItems(
    item: IntercompanyTransactionItem,
    actions: IntercompanyColumnActions,
    t: (key: string) => string,
): React.ReactNode[] {
    const allowed = resolveIntercompanyActions(item, actions);

    const entries: Array<{
        key: IntercompanyWorkflowAction | 'reverse';
        visible: boolean;
        destructive?: boolean;
        run: () => void;
    }> = [
        {
            key: 'submit',
            visible: allowed.submit,
            run: () => actions.onAction('submit', item),
        },
        {
            key: 'approve',
            visible: allowed.approve,
            run: () => actions.onAction('approve', item),
        },
        {
            key: 'post',
            visible: allowed.post,
            run: () => actions.onAction('post', item),
        },
        {
            key: 'reverse',
            visible: allowed.reverse,
            destructive: true,
            run: () => actions.onReverse(item),
        },
        {
            key: 'cancel',
            visible: allowed.cancel,
            destructive: true,
            run: () => actions.onAction('cancel', item),
        },
    ];

    return entries
        .filter((entry) => entry.visible)
        .map((entry) => (
            <DropdownMenuItem
                key={entry.key}
                className={
                    entry.destructive
                        ? 'text-destructive-foreground focus:text-destructive-foreground'
                        : undefined
                }
                onSelect={entry.run}
            >
                {t(`page.intercompany.action.${entry.key}`)}
            </DropdownMenuItem>
        ));
}
