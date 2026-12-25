'use client';

import {
    FinanceAmountCell,
    FinanceCounterpartyCell,
    FinanceDateCell,
    financeActionsColumn,
    financeColumn,
    financeColumnLabel,
} from '@/components/finance/finance-columns';
import type { ColumnDef } from '@tanstack/react-table';
import { CustomerDownPaymentStatusBadge } from './CustomerDownPaymentBadges';
import { formatDownPaymentMoney } from './customer-down-payments-format';
import type { CustomerDownPayment } from './customer-down-payments-helpers';

const label = (key: string, fallback: string) =>
    financeColumnLabel('page.customer_down_payments', key, fallback);

export function createCustomerDownPaymentColumns(): ColumnDef<CustomerDownPayment>[] {
    const columns: ColumnDef<CustomerDownPayment>[] = [
        financeColumn<CustomerDownPayment>({
            id: 'dp_number',
            label: label('dp_number', 'Down Payment No.'),
            accessorKey: 'dp_number',
            mobile: 'title',
            identity: true,
            cell: (item) => (
                <div className="max-w-56 min-w-0">
                    <div
                        className="truncate font-medium text-foreground"
                        title={item.dp_number ?? undefined}
                    >
                        {item.dp_number ?? '—'}
                    </div>
                    {item.reference ? (
                        <div className="truncate text-xs text-muted-foreground">
                            {item.reference}
                        </div>
                    ) : null}
                </div>
            ),
        }),
        financeColumn<CustomerDownPayment>({
            id: 'dp_date',
            label: label('dp_date', 'Date'),
            accessorKey: 'dp_date',
            mobile: 'detail',
            cell: (item) => <FinanceDateCell value={item.dp_date} />,
        }),
        financeColumn<CustomerDownPayment>({
            id: 'customer',
            label: label('customer', 'Customer'),
            accessorFn: (item) => item.customer?.name ?? '—',
            mobile: 'subtitle',
            cell: (item) => (
                <FinanceCounterpartyCell
                    name={item.customer?.name ?? '—'}
                    branchName={item.branch?.name}
                />
            ),
        }),
        financeColumn<CustomerDownPayment>({
            id: 'total_amount',
            label: label('total_amount', 'Total'),
            accessorKey: 'total_amount',
            mobile: 'amount',
            numeric: true,
            cell: (item) => (
                <FinanceAmountCell>
                    {formatDownPaymentMoney(item.total_amount, item.currency)}
                </FinanceAmountCell>
            ),
        }),
        financeColumn<CustomerDownPayment>({
            id: 'applied_amount',
            label: label('applied_amount', 'Applied'),
            accessorKey: 'applied_amount',
            mobile: 'detail',
            numeric: true,
            cell: (item) => (
                <FinanceAmountCell>
                    {formatDownPaymentMoney(item.applied_amount, item.currency)}
                </FinanceAmountCell>
            ),
        }),
        financeColumn<CustomerDownPayment>({
            id: 'remaining_amount',
            label: label('remaining_amount', 'Remaining'),
            accessorKey: 'remaining_amount',
            mobile: 'detail',
            numeric: true,
            cell: (item) => (
                <FinanceAmountCell>
                    {formatDownPaymentMoney(
                        item.remaining_amount,
                        item.currency,
                    )}
                </FinanceAmountCell>
            ),
        }),
        financeColumn<CustomerDownPayment>({
            id: 'status',
            label: label('status', 'Status'),
            accessorKey: 'status',
            mobile: 'badge',
            cell: (item) => (
                <CustomerDownPaymentStatusBadge status={item.status} />
            ),
        }),
        financeActionsColumn<CustomerDownPayment>(),
    ];

    return columns.map((column) => ({
        ...column,
        meta: { ...(column.meta ?? {}), compact: true },
    }));
}
