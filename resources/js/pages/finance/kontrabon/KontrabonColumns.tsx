'use client';

import {
    FinanceAmountCell,
    FinanceCounterpartyCell,
    FinanceDateCell,
    financeActionsColumn,
    financeColumn,
    financeColumnLabel,
} from '@/components/finance/finance-columns';
import { formatCurrency } from '@/utils/formatters';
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

const label = (key: string, fallback: string) =>
    financeColumnLabel('page.kontrabon', key, fallback);

const itemCount = (item: Kontrabon) => item.items_count ?? item.items.length;

export function createKontrabonColumns(): ColumnDef<Kontrabon>[] {
    return [
        financeColumn<Kontrabon>({
            id: 'document_number',
            label: label('document_number', 'Document No.'),
            accessorKey: 'kontrabon_number',
            mobile: 'title',
            identity: true,
            cell: (item) => (
                <div className="max-w-56 min-w-0">
                    <div
                        className="truncate font-medium text-foreground"
                        title={item.kontrabon_number}
                    >
                        {item.kontrabon_number}
                    </div>
                    {item.reference_number ? (
                        <div className="truncate text-xs text-muted-foreground">
                            {item.reference_number}
                        </div>
                    ) : null}
                </div>
            ),
        }),
        financeColumn<Kontrabon>({
            id: 'counterparty',
            label: label('counterparty', 'Counterparty'),
            accessorFn: kontrabonCounterparty,
            mobile: 'subtitle',
            cell: (item) => (
                <FinanceCounterpartyCell
                    name={kontrabonCounterparty(item)}
                    branchName={item.branch?.name}
                />
            ),
        }),
        financeColumn<Kontrabon>({
            id: 'direction',
            label: label('direction', 'Direction'),
            accessorKey: 'type',
            mobile: 'badge',
            cell: (item) => <KontrabonDirectionBadge direction={item.type} />,
        }),
        financeColumn<Kontrabon>({
            id: 'document_date',
            label: label('document_date', 'Document Date'),
            accessorFn: kontrabonDocumentDate,
            mobile: 'detail',
            cell: (item) => (
                <FinanceDateCell value={kontrabonDocumentDate(item)} />
            ),
        }),
        financeColumn<Kontrabon>({
            id: 'agreed_due_date',
            label: label('agreed_due_date', 'Agreed Due Date'),
            accessorKey: 'agreed_due_date',
            mobile: 'detail',
            cell: (item) => <FinanceDateCell value={item.agreed_due_date} />,
        }),
        financeColumn<Kontrabon>({
            id: 'item_count',
            label: label('item_count', 'Invoices / Bills'),
            accessorFn: itemCount,
            mobile: 'detail',
            numeric: true,
            cell: (item) => (
                <div className="text-right text-sm tabular-nums">
                    {itemCount(item)}
                </div>
            ),
        }),
        financeColumn<Kontrabon>({
            id: 'total_amount',
            label: label('total_amount', 'Total Amount'),
            accessorFn: kontrabonTotalAmount,
            mobile: 'amount',
            numeric: true,
            cell: (item) => (
                <FinanceAmountCell>
                    {formatCurrency(kontrabonTotalAmount(item))}
                </FinanceAmountCell>
            ),
        }),
        financeColumn<Kontrabon>({
            id: 'status',
            label: label('status', 'Status'),
            accessorKey: 'status',
            mobile: 'badge',
            cell: (item) => <KontrabonStatusBadge status={item.status} />,
        }),
        financeActionsColumn<Kontrabon>(),
    ];
}
