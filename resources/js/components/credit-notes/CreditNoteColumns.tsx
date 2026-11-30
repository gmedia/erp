'use client';

import { CreditNoteRowActions } from '@/components/credit-notes/CreditNoteRowActions';
import { CreditNote } from '@/types/credit-note';
import { createSelectColumn } from '@/utils/columns';
import { FORMAT_LOCALE } from '@/utils/formatters';
import {
    createBranchDetail,
    createCustomActionsColumn,
    createDocumentColumns,
    createDocumentStatus,
    createLabelBadgeDetail,
    createPartyRelation,
} from '@/utils/mobile-card-meta';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import { ColumnDef } from '@tanstack/react-table';

export const creditNoteColumns: ColumnDef<CreditNote>[] = [
    createSelectColumn<CreditNote>(),
    ...createDocumentColumns<CreditNote>({
        number: {
            accessorKey: 'credit_note_number',
            label: {
                key: 'column.credit_note_number',
                fallback: 'Credit Note Number',
            },
        },
        party: createPartyRelation<CreditNote>({
            accessorKey: 'customer',
            label: { key: 'column.customer', fallback: 'Customer' },
            party: (row) => row.customer,
        }),
        leadingDetails: [createBranchDetail<CreditNote>()],
        date: {
            accessorKey: 'credit_note_date',
            label: {
                key: 'column.credit_note_date',
                fallback: 'Credit Note Date',
            },
        },
        extraDetails: [
            createLabelBadgeDetail<CreditNote>({
                accessorKey: 'reason',
                label: { key: 'column.reason', fallback: 'Reason' },
                value: (row) => row.reason,
            }),
        ],
        status: createDocumentStatus<CreditNote>(),
        total: {
            accessorKey: 'grand_total',
            label: { key: 'column.grand_total', fallback: 'Grand Total' },
            render: (row) => (
                <div className="text-right">
                    {formatCurrencyByRegionalSettings(row.grand_total, {
                        locale: FORMAT_LOCALE,
                        minimumFractionDigits: 0,
                        maximumFractionDigits: 2,
                    })}
                </div>
            ),
        },
    }),
    createCustomActionsColumn<CreditNote>((item, meta) => (
        <CreditNoteRowActions
            item={item}
            onView={meta?.onView}
            onEdit={meta?.onEdit}
            onDelete={meta?.onDelete}
        />
    )),
];
