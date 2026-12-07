'use client';

import { PettyCashTransactionRowActions } from '@/components/petty-cash/PettyCashTransactionRowActions';
import { type PettyCashTransaction } from '@/types/treasury';
import {
    createCurrencyColumn,
    createDateColumn,
    createStatusBadgeColumn,
    createTextColumn,
} from '@/utils/columns';
import { createCustomActionsColumn } from '@/utils/mobile-card-meta';
import { type ColumnDef } from '@tanstack/react-table';

interface PettyCashTransactionColumnOptions {
    onView: (item: PettyCashTransaction) => void;
    onEdit: ((item: PettyCashTransaction) => void) | undefined;
    onDelete: ((item: PettyCashTransaction) => void) | undefined;
}

export function pettyCashTransactionColumns({
    onView,
    onEdit,
    onDelete,
}: Readonly<PettyCashTransactionColumnOptions>): ColumnDef<PettyCashTransaction>[] {
    return [
        createTextColumn<PettyCashTransaction>({
            accessorKey: 'transaction_number',
            label: {
                key: 'page.petty_cash.transaction_number',
                fallback: 'Voucher No.',
            },
            primary: true,
            mobile: 'title',
            description: (row) => row.fund?.name ?? '',
        }),
        createDateColumn<PettyCashTransaction>({
            accessorKey: 'transaction_date',
            label: { key: 'page.petty_cash.date', fallback: 'Date' },
            mobile: 'detail',
        }),
        createCurrencyColumn<PettyCashTransaction>({
            accessorKey: 'amount',
            label: { key: 'page.petty_cash.amount', fallback: 'Amount' },
            mobile: 'detail',
        }),
        createStatusBadgeColumn<PettyCashTransaction>({
            accessorKey: 'status',
            label: { key: 'page.petty_cash.status', fallback: 'Status' },
            mobile: 'badge',
        }),
        createCustomActionsColumn<PettyCashTransaction>((item) => (
            <PettyCashTransactionRowActions
                item={item}
                onView={onView}
                onEdit={onEdit}
                onDelete={onDelete}
            />
        )),
    ];
}
