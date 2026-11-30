'use client';

import { PurchaseRequest } from '@/types/purchase-request';
import {
    createActionsColumn,
    createCurrencyColumn,
    createDateColumn,
    createPriorityBadgeColumn,
    createSelectColumn,
    createSortingHeader,
    createStatusBadgeColumn,
    createTextColumn,
} from '@/utils/columns';
import { FORMAT_LOCALE } from '@/utils/formatters';
import { ColumnDef } from '@tanstack/react-table';

const renderBranchCell = ({ row }: { row: { original: PurchaseRequest } }) => (
    <div>{row.original.branch?.name ?? '-'}</div>
);

const renderDepartmentCell = ({
    row,
}: {
    row: { original: PurchaseRequest };
}) => <div>{row.original.department?.name ?? '-'}</div>;

const renderRequesterCell = ({
    row,
}: {
    row: { original: PurchaseRequest };
}) => <div>{row.original.requester?.name ?? '-'}</div>;

export const purchaseRequestColumns: ColumnDef<PurchaseRequest>[] = [
    createSelectColumn<PurchaseRequest>(),
    createTextColumn<PurchaseRequest>({
        accessorKey: 'pr_number',
        label: { key: 'column.pr_number', fallback: 'PR Number' },
        primary: true,
        mobile: 'title',
    }),
    {
        accessorKey: 'branch',
        meta: {
            mobile: 'detail',
            mobileLabel: { key: 'column.branch', fallback: 'Branch' },
        },
        ...createSortingHeader({ key: 'column.branch', fallback: 'Branch' }),
        cell: renderBranchCell,
    },
    {
        accessorKey: 'department',
        meta: {
            mobile: 'detail',
            mobileLabel: { key: 'column.department', fallback: 'Department' },
        },
        ...createSortingHeader({
            key: 'column.department',
            fallback: 'Department',
        }),
        cell: renderDepartmentCell,
    },
    {
        accessorKey: 'requester',
        meta: {
            mobile: 'subtitle',
            mobileLabel: { key: 'column.requester', fallback: 'Requester' },
        },
        ...createSortingHeader({
            key: 'column.requester',
            fallback: 'Requester',
        }),
        cell: renderRequesterCell,
    },
    createDateColumn<PurchaseRequest>({
        accessorKey: 'request_date',
        label: { key: 'column.request_date', fallback: 'Request Date' },
        mobile: 'detail',
    }),
    createDateColumn<PurchaseRequest>({
        accessorKey: 'required_date',
        label: { key: 'column.required_date', fallback: 'Required Date' },
        mobile: 'hidden',
    }),
    createPriorityBadgeColumn<PurchaseRequest>({
        accessorKey: 'priority',
        label: { key: 'column.priority', fallback: 'Priority' },
        mobile: 'hidden',
    }),
    createStatusBadgeColumn<PurchaseRequest>({
        accessorKey: 'status',
        label: { key: 'column.status', fallback: 'Status' },
        mobile: 'badge',
    }),
    createCurrencyColumn<PurchaseRequest>({
        accessorKey: 'estimated_amount',
        label: {
            key: 'column.estimated_amount',
            fallback: 'Estimated Amount',
        },
        locale: FORMAT_LOCALE,
        minimumFractionDigits: 0,
        maximumFractionDigits: 2,
        mobile: 'amount',
    }),
    createActionsColumn<PurchaseRequest>(),
];
