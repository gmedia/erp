'use client';

import { SupplierBillRowActions } from '@/components/supplier-bills/SupplierBillRowActions';
import { SupplierBill } from '@/types/supplier-bill';
import {
    type CustomTableMeta,
    createDateColumn,
    createSelectColumn,
    createSortingHeader,
    createStatusBadgeColumn,
    createTextColumn,
} from '@/utils/columns';
import { FORMAT_LOCALE } from '@/utils/formatters';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import { ColumnDef } from '@tanstack/react-table';

const renderSupplierCell = ({ row }: { row: { original: SupplierBill } }) => (
    <div>{row.original.supplier?.name ?? '-'}</div>
);

const renderBranchCell = ({ row }: { row: { original: SupplierBill } }) => (
    <div>{row.original.branch?.name ?? '-'}</div>
);

export const supplierBillColumns: ColumnDef<SupplierBill>[] = [
    createSelectColumn<SupplierBill>(),
    createTextColumn<SupplierBill>({
        accessorKey: 'bill_number',
        label: { key: 'column.bill_number', fallback: 'Bill Number' },
        primary: true,
        mobile: 'title',
    }),
    {
        accessorKey: 'supplier',
        meta: {
            mobile: 'subtitle',
            mobileLabel: { key: 'column.supplier', fallback: 'Supplier' },
        },
        ...createSortingHeader({
            key: 'column.supplier',
            fallback: 'Supplier',
        }),
        cell: renderSupplierCell,
    },
    {
        accessorKey: 'branch',
        meta: {
            mobile: 'detail',
            mobileLabel: { key: 'column.branch', fallback: 'Branch' },
        },
        ...createSortingHeader({ key: 'column.branch', fallback: 'Branch' }),
        cell: renderBranchCell,
    },
    createDateColumn<SupplierBill>({
        accessorKey: 'bill_date',
        label: { key: 'column.bill_date', fallback: 'Bill Date' },
        mobile: 'detail',
    }),
    createDateColumn<SupplierBill>({
        accessorKey: 'due_date',
        label: { key: 'column.due_date', fallback: 'Due Date' },
        mobile: 'detail',
    }),
    createTextColumn<SupplierBill>({
        accessorKey: 'currency',
        label: { key: 'column.currency', fallback: 'Currency' },
        mobile: 'hidden',
    }),
    createStatusBadgeColumn<SupplierBill>({
        accessorKey: 'status',
        label: { key: 'column.status', fallback: 'Status' },
        mobile: 'badge',
    }),
    {
        accessorKey: 'grand_total',
        meta: {
            numeric: true,
            mobile: 'amount',
            mobileLabel: { key: 'column.grand_total', fallback: 'Grand Total' },
        },
        ...createSortingHeader(
            { key: 'column.grand_total', fallback: 'Grand Total' },
            { align: 'right' },
        ),
        cell: ({ row }) => (
            <div className="text-right">
                {formatCurrencyByRegionalSettings(row.original.grand_total, {
                    locale: FORMAT_LOCALE,
                    currency: row.original.currency || undefined,
                    minimumFractionDigits: 0,
                    maximumFractionDigits: 2,
                })}
            </div>
        ),
    },
    {
        accessorKey: 'amount_due',
        meta: {
            numeric: true,
            mobile: 'detail',
            mobileLabel: { key: 'column.amount_due', fallback: 'Amount Due' },
        },
        ...createSortingHeader(
            { key: 'column.amount_due', fallback: 'Amount Due' },
            { align: 'right' },
        ),
        cell: ({ row }) => {
            const { status, amount_due: amountDue, currency } = row.original;
            const hasNoDue = ['draft', 'void', 'cancelled'].includes(
                status ?? '',
            );

            return (
                <div
                    className={`text-right ${Number(amountDue) < 0 ? 'text-destructive' : ''}`}
                >
                    {hasNoDue
                        ? '-'
                        : formatCurrencyByRegionalSettings(amountDue, {
                              locale: FORMAT_LOCALE,
                              currency: currency || undefined,
                              minimumFractionDigits: 0,
                              maximumFractionDigits: 2,
                          })}
                </div>
            );
        },
    },
    {
        id: 'actions_custom',
        enableHiding: false,
        size: 56,
        cell: ({ row, table }) => {
            const meta = table.options.meta as
                | CustomTableMeta<SupplierBill>
                | undefined;
            return (
                <SupplierBillRowActions
                    item={row.original}
                    onView={meta?.onView}
                    onEdit={meta?.onEdit}
                    onDelete={meta?.onDelete}
                />
            );
        },
    },
];
