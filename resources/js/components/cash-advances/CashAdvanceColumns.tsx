'use client';

import { createTreasuryDocumentColumns } from '@/components/treasury/treasuryDocumentColumns';
import { type CashAdvance } from '@/types/treasury';
import { type ColumnDef } from '@tanstack/react-table';

interface CashAdvanceColumnOptions {
    onEdit?: (item: CashAdvance) => void;
    onDelete?: (item: CashAdvance) => void;
}

export function cashAdvanceColumns({
    onEdit,
    onDelete,
}: Readonly<CashAdvanceColumnOptions>): ColumnDef<CashAdvance>[] {
    return createTreasuryDocumentColumns<CashAdvance>({
        numberKey: 'advance_number',
        dateKey: 'request_date',
        amountKey: 'amount',
        labels: {
            number: {
                key: 'page.cash_advances.number',
                fallback: 'Advance No.',
            },
            employee: {
                key: 'page.cash_advances.employee',
                fallback: 'Employee',
            },
            date: {
                key: 'page.cash_advances.request_date',
                fallback: 'Request date',
            },
            amount: { key: 'page.cash_advances.amount', fallback: 'Amount' },
            status: { key: 'page.cash_advances.status', fallback: 'Status' },
        },
        description: (row) => row.purpose,
        onEdit,
        onDelete,
    });
}
