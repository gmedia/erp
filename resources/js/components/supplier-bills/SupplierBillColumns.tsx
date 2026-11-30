'use client';

import { SupplierBillRowActions } from '@/components/supplier-bills/SupplierBillRowActions';
import { SupplierBill } from '@/types/supplier-bill';
import { type CustomTableMeta, createSelectColumn } from '@/utils/columns';
import { FORMAT_LOCALE } from '@/utils/formatters';
import { createDocumentColumns } from '@/utils/mobile-card-meta';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import { ColumnDef } from '@tanstack/react-table';

export const supplierBillColumns: ColumnDef<SupplierBill>[] = [
    createSelectColumn<SupplierBill>(),
    ...createDocumentColumns<SupplierBill>({
        number: {
            accessorKey: 'bill_number',
            label: { key: 'column.bill_number', fallback: 'Bill Number' },
        },
        party: {
            accessorKey: 'supplier',
            label: { key: 'column.supplier', fallback: 'Supplier' },
            render: (row) => <div>{row.supplier?.name ?? '-'}</div>,
        },
        leadingDetails: [
            {
                kind: 'text',
                accessorKey: 'branch',
                label: { key: 'column.branch', fallback: 'Branch' },
                mobile: 'detail',
                render: (row) => <div>{row.branch?.name ?? '-'}</div>,
            },
        ],
        date: {
            accessorKey: 'bill_date',
            label: { key: 'column.bill_date', fallback: 'Bill Date' },
        },
        extraDetails: [
            {
                kind: 'date',
                accessorKey: 'due_date',
                label: { key: 'column.due_date', fallback: 'Due Date' },
                mobile: 'detail',
            },
        ],
        currency: true,
        status: {
            accessorKey: 'status',
            label: { key: 'column.status', fallback: 'Status' },
        },
        total: {
            accessorKey: 'grand_total',
            label: { key: 'column.grand_total', fallback: 'Grand Total' },
            render: (row) => (
                <div className="text-right">
                    {formatCurrencyByRegionalSettings(row.grand_total, {
                        locale: FORMAT_LOCALE,
                        currency: row.currency || undefined,
                        minimumFractionDigits: 0,
                        maximumFractionDigits: 2,
                    })}
                </div>
            ),
        },
        trailingDetails: [
            {
                kind: 'amount',
                accessorKey: 'amount_due',
                label: { key: 'column.amount_due', fallback: 'Amount Due' },
                mobile: 'detail',
                render: (row) => {
                    const hasNoDue = ['draft', 'void', 'cancelled'].includes(
                        row.status ?? '',
                    );

                    return (
                        <div
                            className={`text-right ${Number(row.amount_due) < 0 ? 'text-destructive' : ''}`}
                        >
                            {hasNoDue
                                ? '-'
                                : formatCurrencyByRegionalSettings(
                                      row.amount_due,
                                      {
                                          locale: FORMAT_LOCALE,
                                          currency: row.currency || undefined,
                                          minimumFractionDigits: 0,
                                          maximumFractionDigits: 2,
                                      },
                                  )}
                        </div>
                    );
                },
            },
        ],
    }),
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
