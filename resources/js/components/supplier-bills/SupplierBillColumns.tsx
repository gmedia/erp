'use client';

import { SupplierBillRowActions } from '@/components/supplier-bills/SupplierBillRowActions';
import { SupplierBill } from '@/types/supplier-bill';
import { createSelectColumn } from '@/utils/columns';
import { FORMAT_LOCALE } from '@/utils/formatters';
import {
    createAmountDetail,
    createBranchDetail,
    createCustomActionsColumn,
    createDocumentColumns,
    createDocumentStatus,
    createDueDateDetail,
    createPartyRelation,
} from '@/utils/mobile-card-meta';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import { ColumnDef } from '@tanstack/react-table';

export const supplierBillColumns: ColumnDef<SupplierBill>[] = [
    createSelectColumn<SupplierBill>(),
    ...createDocumentColumns<SupplierBill>({
        number: {
            accessorKey: 'bill_number',
            label: { key: 'column.bill_number', fallback: 'Bill Number' },
        },
        party: createPartyRelation<SupplierBill>({
            accessorKey: 'supplier',
            label: { key: 'column.supplier', fallback: 'Supplier' },
            party: (row) => row.supplier,
        }),
        leadingDetails: [createBranchDetail<SupplierBill>()],
        date: {
            accessorKey: 'bill_date',
            label: { key: 'column.bill_date', fallback: 'Bill Date' },
        },
        extraDetails: [createDueDateDetail<SupplierBill>()],
        currency: true,
        status: createDocumentStatus<SupplierBill>(),
        total: {
            accessorKey: 'grand_total',
            label: { key: 'column.grand_total', fallback: 'Grand Total' },
            render: (row) => (
                <div className="text-right tabular-nums">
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
            createAmountDetail<SupplierBill>({
                accessorKey: 'amount_due',
                label: { key: 'column.amount_due', fallback: 'Amount Due' },
                mobile: 'detail',
                render: (row) => {
                    const hasNoDue = ['draft', 'void', 'cancelled'].includes(
                        row.status ?? '',
                    );

                    return (
                        <div
                            className={`text-right tabular-nums ${Number(row.amount_due) < 0 ? 'text-destructive-foreground' : ''}`}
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
            }),
        ],
    }),
    createCustomActionsColumn<SupplierBill>((item, meta) => (
        <SupplierBillRowActions
            item={item}
            onView={meta?.onView}
            onEdit={meta?.onEdit}
            onDelete={meta?.onDelete}
        />
    )),
];
