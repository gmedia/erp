'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { Badge } from '@/components/ui/badge';
import { statusBadgeVariant } from '@/lib/status-badge';
import { Employee } from '@/types/entity';
import {
    createActionsColumn,
    createEmailColumn,
    createPhoneColumn,
    createSelectColumn,
    createSortingHeader,
    createTextColumn,
} from '@/utils/columns';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import { FORMAT_LOCALE } from '@/utils/formatters';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import { ColumnDef } from '@tanstack/react-table';

export const employeeColumns: ColumnDef<Employee>[] = [
    createSelectColumn<Employee>(),
    {
        id: 'employee_id',
        accessorKey: 'employee_id',
        meta: {
            mobile: 'subtitle',
            mobileLabel: { key: 'column.nik', fallback: 'NIK' },
        },
        ...createSortingHeader({ key: 'column.nik', fallback: 'NIK' }),
        cell: ({ row }) => <div>{row.original.employee_id}</div>,
    },
    createTextColumn<Employee>({
        accessorKey: 'name',
        label: { key: 'column.name', fallback: 'Name' },
        primary: true,
        description: (row) => row.current_employment?.position?.name ?? null,
        mobile: 'title',
    }),
    {
        id: 'employments.employment_status',
        accessorFn: (row) => row.current_employment?.employment_status,
        meta: {
            mobile: 'badge',
            mobileLabel: { key: 'column.status', fallback: 'Status' },
        },
        ...createSortingHeader({ key: 'column.status', fallback: 'Status' }),
        cell: ({ row }) => {
            const status = row.original.current_employment?.employment_status;
            if (!status) {
                return <div>-</div>;
            }

            const label =
                status === 'intern'
                    ? { key: 'status.intern', fallback: 'Intern' }
                    : { key: 'status.regular', fallback: 'Regular' };
            return (
                <Badge variant={statusBadgeVariant(status)}>
                    <LabelText label={label} />
                </Badge>
            );
        },
    },
    createEmailColumn<Employee>({
        accessorKey: 'email',
        label: { key: 'column.email', fallback: 'Email' },
        mobile: 'hidden',
    }),
    createPhoneColumn<Employee>({
        accessorKey: 'phone',
        label: { key: 'column.phone', fallback: 'Phone' },
        mobile: 'hidden',
    }),
    {
        id: 'employments.department_id',
        accessorFn: (row) => row.current_employment?.department?.name,
        meta: {
            mobile: 'detail',
            mobileLabel: { key: 'column.department', fallback: 'Department' },
        },
        ...createSortingHeader({
            key: 'column.department',
            fallback: 'Department',
        }),
        cell: ({ row }) => (
            <div>
                {row.original.current_employment?.department?.name ?? '-'}
            </div>
        ),
    },
    {
        id: 'employments.position_id',
        accessorFn: (row) => row.current_employment?.position?.name,
        meta: {
            mobile: 'hidden',
            mobileLabel: { key: 'column.position', fallback: 'Position' },
        },
        ...createSortingHeader({
            key: 'column.position',
            fallback: 'Position',
        }),
        cell: ({ row }) => (
            <div>{row.original.current_employment?.position?.name ?? '-'}</div>
        ),
    },
    {
        id: 'employments.branch_id',
        accessorFn: (row) => row.current_employment?.branch?.name,
        meta: {
            mobile: 'detail',
            mobileLabel: { key: 'column.branch', fallback: 'Branch' },
        },
        ...createSortingHeader({ key: 'column.branch', fallback: 'Branch' }),
        cell: ({ row }) => (
            <div>{row.original.current_employment?.branch?.name ?? '-'}</div>
        ),
    },
    {
        id: 'employments.salary',
        accessorFn: (row) => row.current_employment?.salary,
        meta: {
            mobile: 'amount',
            mobileLabel: { key: 'column.salary', fallback: 'Salary' },
        },
        ...createSortingHeader(
            { key: 'column.salary', fallback: 'Salary' },
            { align: 'right' },
        ),
        cell: ({ row }) => (
            <div className="text-right tabular-nums">
                {formatCurrencyByRegionalSettings(
                    row.original.current_employment?.salary ?? '',
                    { locale: FORMAT_LOCALE },
                )}
            </div>
        ),
    },
    {
        id: 'employments.hire_date',
        accessorFn: (row) => row.current_employment?.hire_date,
        meta: {
            mobile: 'detail',
            mobileLabel: { key: 'column.hire_date', fallback: 'Hire Date' },
        },
        ...createSortingHeader({
            key: 'column.hire_date',
            fallback: 'Hire Date',
        }),
        cell: ({ row }) => (
            <div>
                {formatDateByRegionalSettings(
                    row.original.current_employment?.hire_date,
                )}
            </div>
        ),
    },
    createActionsColumn<Employee>(),
];
