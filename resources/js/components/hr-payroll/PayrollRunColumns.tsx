'use client';

import { TranslatedText } from '@/components/common/TranslatedText';
import { PayrollRunRowActions } from '@/components/hr-payroll/PayrollRunRowActions';
import { type PayrollRun } from '@/types/hr-payroll';
import {
    createAmountDetail,
    createCustomActionsColumn,
    createDocumentColumns,
    createDocumentStatus,
    createPartyRelation,
} from '@/utils/mobile-card-meta';
import { type ColumnDef } from '@tanstack/react-table';

interface PayrollRunColumnOptions {
    onView: (item: PayrollRun) => void;
    onEdit: ((item: PayrollRun) => void) | undefined;
    onDelete: ((item: PayrollRun) => void) | undefined;
}

function periodLabel(row: PayrollRun): string {
    return `${String(row.period_month).padStart(2, '0')}/${row.period_year}`;
}

/** Kolom sekunder yang disembunyikan di desktop tetap tampil di kartu ponsel. */
const MOBILE_VISIBLE_COLUMNS = new Set(['calculated_at', 'employee_count']);

function keepOnMobileCards(
    column: ColumnDef<PayrollRun>,
): ColumnDef<PayrollRun> {
    const key = (column as { accessorKey?: string }).accessorKey;

    if (key === undefined || !MOBILE_VISIBLE_COLUMNS.has(key)) {
        return column;
    }

    return { ...column, meta: { ...column.meta, mobileCardVisible: true } };
}

export function payrollRunColumns({
    onView,
    onEdit,
    onDelete,
}: Readonly<PayrollRunColumnOptions>): ColumnDef<PayrollRun>[] {
    return [
        ...createDocumentColumns<PayrollRun>({
            number: {
                accessorKey: 'document_number',
                label: {
                    key: 'column.document_number',
                    fallback: 'Document No.',
                },
            },
            party: createPartyRelation<PayrollRun>({
                accessorKey: 'branch',
                label: { key: 'column.branch', fallback: 'Branch' },
                party: (row) => row.branch,
            }),
            leadingDetails: [
                {
                    kind: 'text',
                    accessorKey: 'run_type',
                    label: { key: 'column.run_type', fallback: 'Run Type' },
                    mobile: 'detail',
                    render: (row) => (
                        <TranslatedText
                            k={`form_fields.payroll_runs.type_${row.run_type}`}
                            fallback={row.run_type}
                        />
                    ),
                },
            ],
            date: {
                accessorKey: 'calculated_at',
                label: { key: 'column.calculated_at', fallback: 'Calculated' },
            },
            extraDetails: [
                {
                    kind: 'text',
                    accessorKey: 'period_month',
                    label: { key: 'column.period', fallback: 'Period' },
                    mobile: 'detail',
                    render: (row) => <div>{periodLabel(row)}</div>,
                },
                {
                    kind: 'text',
                    accessorKey: 'employee_count',
                    label: {
                        key: 'column.employee_count',
                        fallback: 'Employees',
                    },
                    mobile: 'detail',
                },
            ],
            status: createDocumentStatus<PayrollRun>(),
            total: {
                accessorKey: 'total_net_pay',
                label: { key: 'column.total_net_pay', fallback: 'Net Pay' },
            },
            trailingDetails: [
                createAmountDetail<PayrollRun>({
                    accessorKey: 'total_gross',
                    label: { key: 'column.total_gross', fallback: 'Gross' },
                    mobile: 'detail',
                }),
            ],
        }).map(keepOnMobileCards),
        createCustomActionsColumn<PayrollRun>((item) => (
            <PayrollRunRowActions
                item={item}
                onView={onView}
                onEdit={onEdit}
                onDelete={onDelete}
            />
        )),
    ];
}
