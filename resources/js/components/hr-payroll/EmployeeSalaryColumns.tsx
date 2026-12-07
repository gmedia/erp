'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { type EmployeeSalaryComponent } from '@/types/hr-payroll';
import {
    createActionsColumn,
    createActiveStatusColumn,
    createCurrencyColumn,
    createDateColumn,
    createTextColumn,
} from '@/utils/columns';
import { type ColumnDef } from '@tanstack/react-table';

interface EmployeeSalaryColumnOptions {
    onEdit: ((item: EmployeeSalaryComponent) => void) | undefined;
    onDelete: ((item: EmployeeSalaryComponent) => void) | undefined;
}

export function employeeSalaryColumns({
    onEdit,
    onDelete,
}: Readonly<EmployeeSalaryColumnOptions>): ColumnDef<EmployeeSalaryComponent>[] {
    return [
        {
            id: 'employee_name',
            accessorFn: (row) => row.employee?.name ?? '',
            header: () => (
                <LabelText
                    label={{ key: 'column.employee', fallback: 'Employee' }}
                />
            ),
            meta: {
                headerLabel: { key: 'column.employee', fallback: 'Employee' },
                mobile: 'title',
            },
            cell: ({ row }) => (
                <div className="max-w-56 min-w-0">
                    <div className="truncate font-medium text-foreground">
                        {row.original.employee?.name ?? '-'}
                    </div>
                    <div className="truncate text-xs text-muted-foreground">
                        {row.original.payroll_component?.name ?? '-'}
                    </div>
                </div>
            ),
        },
        {
            id: 'component_name',
            accessorFn: (row) => row.payroll_component?.name ?? '',
            header: () => (
                <LabelText
                    label={{ key: 'column.component', fallback: 'Component' }}
                />
            ),
            meta: {
                headerLabel: {
                    key: 'column.component',
                    fallback: 'Component',
                },
                mobile: 'hidden',
            },
            cell: ({ row }) => row.original.payroll_component?.code ?? '-',
        },
        createCurrencyColumn<EmployeeSalaryComponent>({
            accessorKey: 'amount',
            label: { key: 'column.amount', fallback: 'Amount' },
            currency: 'IDR',
            mobile: 'amount',
        }),
        createDateColumn<EmployeeSalaryComponent>({
            accessorKey: 'effective_from',
            label: { key: 'column.effective_from', fallback: 'Effective From' },
            mobile: 'detail',
        }),
        createTextColumn<EmployeeSalaryComponent>({
            accessorKey: 'notes',
            label: { key: 'column.notes', fallback: 'Notes' },
            mobile: 'hidden',
        }),
        createActiveStatusColumn<EmployeeSalaryComponent>(),
        createActionsColumn<EmployeeSalaryComponent>({ onEdit, onDelete }),
    ];
}
