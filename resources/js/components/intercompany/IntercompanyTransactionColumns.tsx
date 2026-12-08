'use client';

import { GenericActions } from '@/components/common/ActionsDropdown';
import { createMetaColumn } from '@/components/hr-overtime/hr-overtime-helpers';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { useTranslation } from '@/contexts/i18n-context';
import { createDateColumn, createTextColumn } from '@/utils/columns';
import { FORMAT_LOCALE } from '@/utils/formatters';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import type { ColumnDef } from '@tanstack/react-table';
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

export function createIntercompanyTransactionColumns(
    actions: IntercompanyColumnActions,
): ColumnDef<IntercompanyTransactionItem>[] {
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
                `${row.source_journal_entry?.entry_number ?? ''} ${row.target_journal_entry?.entry_number ?? ''}`,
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
        {
            id: 'actions',
            enableHiding: false,
            size: 56,
            cell: ({ row }) => (
                <IntercompanyRowActions item={row.original} actions={actions} />
            ),
        },
    ];
}

/** Tautan ke kedua jurnal cermin: `/journal-entries?search=<nomor jurnal>` (Rule 10). */
function PairedJournalLinks({
    item,
}: Readonly<{ item: IntercompanyTransactionItem }>) {
    const journals = [item.source_journal_entry, item.target_journal_entry];

    if (journals.every((journal) => journal === null)) {
        return <span className="text-muted-foreground">-</span>;
    }

    return (
        <span className="flex flex-col gap-0.5">
            {journals.map((journal, index) =>
                journal ? (
                    <Link
                        key={journal.entry_number}
                        to={journalSearchUrl(journal.entry_number)}
                        className="text-primary underline"
                        data-testid={
                            index === 0
                                ? 'intercompany-source-journal-link'
                                : 'intercompany-target-journal-link'
                        }
                    >
                        {journal.entry_number}
                    </Link>
                ) : null,
            )}
        </span>
    );
}

function IntercompanyRowActions({
    item,
    actions,
}: Readonly<{
    item: IntercompanyTransactionItem;
    actions: IntercompanyColumnActions;
}>) {
    const { t } = useTranslation();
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

    const workflowItems = entries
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

    return (
        <GenericActions
            item={item}
            onEdit={allowed.edit ? actions.onEdit : undefined}
            onDelete={allowed.delete ? actions.onDelete : undefined}
            extraItems={workflowItems}
        />
    );
}
