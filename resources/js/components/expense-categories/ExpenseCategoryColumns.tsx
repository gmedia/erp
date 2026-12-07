'use client';

import { type ExpenseCategory } from '@/types/treasury';
import {
    createActionsColumn,
    createActiveStatusColumn,
    createCurrencyColumn,
    createTextColumn,
} from '@/utils/columns';
import { type ColumnDef } from '@tanstack/react-table';

interface ExpenseCategoryColumnOptions {
    canEdit: boolean;
    canDelete: boolean;
    onEdit: (item: ExpenseCategory) => void;
    onDelete: (item: ExpenseCategory) => void;
}

export function expenseCategoryColumns({
    canEdit,
    canDelete,
    onEdit,
    onDelete,
}: Readonly<ExpenseCategoryColumnOptions>): ColumnDef<ExpenseCategory>[] {
    return [
        createTextColumn<ExpenseCategory>({
            accessorKey: 'code',
            label: { key: 'column.code', fallback: 'Code' },
            primary: true,
            mobile: 'title',
            description: (row) => row.name,
        }),
        createTextColumn<ExpenseCategory>({
            accessorKey: 'name',
            label: { key: 'column.name', fallback: 'Name' },
            mobile: 'detail',
        }),
        createCurrencyColumn<ExpenseCategory>({
            accessorKey: 'max_amount_per_claim',
            label: {
                key: 'column.max_amount_per_claim',
                fallback: 'Max per claim',
            },
            currency: 'IDR',
            mobile: 'detail',
        }),
        createActiveStatusColumn<ExpenseCategory>(),
        createActionsColumn<ExpenseCategory>({
            onEdit: canEdit ? onEdit : undefined,
            onDelete: canDelete ? onDelete : undefined,
        }),
    ];
}
