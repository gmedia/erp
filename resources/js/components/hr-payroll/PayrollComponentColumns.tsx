'use client';

import { TranslatedText } from '@/components/common/TranslatedText';
import { YesNoBadge } from '@/components/hr-payroll/YesNoBadge';
import { Badge } from '@/components/ui/badge';
import { type PayrollComponent } from '@/types/hr-payroll';
import {
    createActionsColumn,
    createActiveStatusColumn,
    createNumberColumn,
    createTextColumn,
} from '@/utils/columns';
import { type ColumnDef } from '@tanstack/react-table';

interface PayrollComponentColumnOptions {
    onEdit: ((item: PayrollComponent) => void) | undefined;
    onDelete: ((item: PayrollComponent) => void) | undefined;
}

export function payrollComponentColumns({
    onEdit,
    onDelete,
}: Readonly<PayrollComponentColumnOptions>): ColumnDef<PayrollComponent>[] {
    return [
        createTextColumn<PayrollComponent>({
            accessorKey: 'code',
            label: { key: 'column.code', fallback: 'Code' },
            primary: true,
            mobile: 'title',
            description: (row) => row.name,
        }),
        createTextColumn<PayrollComponent>({
            accessorKey: 'name',
            label: { key: 'column.name', fallback: 'Name' },
            mobile: 'hidden',
        }),
        {
            accessorKey: 'type',
            header: () => <TranslatedText k="column.type" fallback="Type" />,
            meta: {
                headerLabel: { key: 'column.type', fallback: 'Type' },
                mobile: 'detail',
            },
            cell: ({ row }) => (
                <Badge variant="outline">
                    <TranslatedText
                        k={`form_fields.payroll_components.type_${row.original.type}`}
                        fallback={row.original.type}
                    />
                </Badge>
            ),
        },
        {
            accessorKey: 'calculation_type',
            header: () => (
                <TranslatedText
                    k="column.calculation_type"
                    fallback="Calculation"
                />
            ),
            meta: {
                headerLabel: {
                    key: 'column.calculation_type',
                    fallback: 'Calculation',
                },
                mobile: 'detail',
            },
            cell: ({ row }) => (
                <TranslatedText
                    k={`form_fields.payroll_components.calc_${row.original.calculation_type}`}
                    fallback={row.original.calculation_type}
                />
            ),
        },
        {
            accessorKey: 'is_taxable',
            header: () => (
                <TranslatedText k="column.taxable" fallback="Taxable" />
            ),
            meta: {
                headerLabel: { key: 'column.taxable', fallback: 'Taxable' },
                mobile: 'detail',
            },
            cell: ({ row }) => <YesNoBadge value={row.original.is_taxable} />,
        },
        createNumberColumn<PayrollComponent>({
            accessorKey: 'sort_order',
            label: { key: 'column.sort_order', fallback: 'Order' },
            mobile: 'hidden',
        }),
        createActiveStatusColumn<PayrollComponent>(),
        createActionsColumn<PayrollComponent>({ onEdit, onDelete }),
    ];
}
