'use client';

import { createTreasuryDocumentColumns } from '@/components/treasury/treasuryDocumentColumns';
import { type ExpenseClaim } from '@/types/treasury';
import { type ColumnDef } from '@tanstack/react-table';

interface ExpenseClaimColumnOptions {
    onDelete?: (item: ExpenseClaim) => void;
}

export function expenseClaimColumns({
    onDelete,
}: Readonly<ExpenseClaimColumnOptions>): ColumnDef<ExpenseClaim>[] {
    return createTreasuryDocumentColumns<ExpenseClaim>({
        numberKey: 'claim_number',
        dateKey: 'claim_date',
        amountKey: 'total_amount',
        labels: {
            number: {
                key: 'page.expense_claims.number',
                fallback: 'Claim No.',
            },
            employee: {
                key: 'page.expense_claims.employee',
                fallback: 'Employee',
            },
            date: {
                key: 'page.expense_claims.claim_date',
                fallback: 'Claim date',
            },
            amount: {
                key: 'page.expense_claims.total_amount',
                fallback: 'Total',
            },
            status: { key: 'page.expense_claims.status', fallback: 'Status' },
        },
        description: (row) =>
            row.notes ?? row.cash_advance?.advance_number ?? '',
        onDelete,
    });
}
