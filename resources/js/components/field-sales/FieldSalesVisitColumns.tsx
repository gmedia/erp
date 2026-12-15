'use client';

import { OfflineSyncBadge } from '@/components/common/OfflineSyncBadge';
import { LabelText } from '@/components/common/TranslatedText';
import { buildOperationUrl } from '@/lib/offline/operations';
import { createActionsColumn } from '@/utils/columns';
import { formatDateTimeByRegionalSettings } from '@/utils/date-format';
import type { ColumnDef } from '@tanstack/react-table';

import { FieldSalesStatusBadge } from './FieldSalesStatusBadge';
import {
    fieldSalesVisitParty,
    fieldSalesVisitTitle,
    type FieldSalesVisit,
} from './field-sales-helpers';

const VISIT_LABEL = {
    key: 'field_sales.page.columns.visit',
    fallback: 'Visit',
};
const SALES_LABEL = {
    key: 'field_sales.page.columns.sales',
    fallback: 'Sales',
};
const PARTY_LABEL = {
    key: 'field_sales.page.columns.customer_lead',
    fallback: 'Customer / Lead',
};
const CHECK_IN_LABEL = {
    key: 'field_sales.page.columns.check_in',
    fallback: 'Check-in',
};
const CHECK_OUT_LABEL = {
    key: 'field_sales.page.columns.check_out',
    fallback: 'Check-out',
};
const STATUS_LABEL = {
    key: 'field_sales.page.columns.status',
    fallback: 'Status',
};

export function createFieldSalesVisitColumns(): ColumnDef<FieldSalesVisit>[] {
    return [
        {
            id: 'visit',
            accessorFn: (row) => fieldSalesVisitTitle(row),
            header: () => <LabelText label={VISIT_LABEL} />,
            meta: { mobile: 'title', mobileLabel: VISIT_LABEL },
            enableSorting: false,
            cell: ({ row }) => (
                <div className="min-w-0">
                    <div className="truncate font-medium">
                        {row.original.purpose
                            ? row.original.purpose
                            : `#${row.original.ulid.slice(-8)}`}
                    </div>
                    <div className="mt-1 flex flex-wrap gap-1">
                        <OfflineSyncBadge
                            url={buildOperationUrl(
                                'fieldSales.checkOut',
                                row.original.ulid,
                            )}
                        />
                        <OfflineSyncBadge
                            url={buildOperationUrl(
                                'fieldSales.attachPhoto',
                                row.original.ulid,
                            )}
                        />
                    </div>
                </div>
            ),
        },
        {
            id: 'sales_user',
            accessorFn: (row) => row.sales_user?.name ?? '',
            header: () => <LabelText label={SALES_LABEL} />,
            meta: { mobile: 'subtitle', mobileLabel: SALES_LABEL },
            enableSorting: false,
            cell: ({ row }) => row.original.sales_user?.name ?? '-',
        },
        {
            id: 'customer_lead',
            accessorFn: (row) => fieldSalesVisitParty(row) ?? '',
            header: () => <LabelText label={PARTY_LABEL} />,
            meta: { mobile: 'detail', mobileLabel: PARTY_LABEL },
            enableSorting: false,
            cell: ({ row }) => fieldSalesVisitParty(row.original) ?? '-',
        },
        {
            id: 'check_in_at',
            accessorKey: 'check_in_at',
            header: () => <LabelText label={CHECK_IN_LABEL} />,
            meta: { mobile: 'detail', mobileLabel: CHECK_IN_LABEL },
            enableSorting: false,
            cell: ({ row }) =>
                formatDateTimeByRegionalSettings(row.original.check_in_at),
        },
        {
            id: 'check_out_at',
            accessorKey: 'check_out_at',
            header: () => <LabelText label={CHECK_OUT_LABEL} />,
            meta: { mobile: 'detail', mobileLabel: CHECK_OUT_LABEL },
            enableSorting: false,
            cell: ({ row }) =>
                formatDateTimeByRegionalSettings(row.original.check_out_at),
        },
        {
            id: 'status',
            accessorKey: 'status',
            header: () => <LabelText label={STATUS_LABEL} />,
            meta: { mobile: 'badge', mobileLabel: STATUS_LABEL },
            enableSorting: false,
            cell: ({ row }) => (
                <FieldSalesStatusBadge status={row.original.status} />
            ),
        },
        createActionsColumn<FieldSalesVisit>(),
    ];
}
