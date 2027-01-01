'use client';

import {
    financeActionsColumn,
    financeColumn,
} from '@/components/finance/finance-columns';
import { Badge, type BadgeVariant } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/i18n-context';
import { formatDate } from '@/utils/formatters';
import type { ColumnDef } from '@tanstack/react-table';
import type { PurchaseRfq } from './types';

const STATUS_VARIANTS: Record<string, BadgeVariant> = {
    draft: 'neutral',
    sent: 'info',
    evaluating: 'warning',
    awarded: 'success',
    cancelled: 'destructive-soft',
};

export function PurchaseRfqStatusBadge({
    status,
}: Readonly<{ status: string }>) {
    const { t } = useTranslation();

    return (
        <Badge variant={STATUS_VARIANTS[status] ?? 'outline'}>
            {t(`purchase_rfq.status.${status}`)}
        </Badge>
    );
}

export function SupplierStatusBadge({ status }: Readonly<{ status: string }>) {
    const { t } = useTranslation();
    const variant: BadgeVariant =
        status === 'quoted'
            ? 'success'
            : status === 'declined'
              ? 'destructive-soft'
              : 'outline';

    return (
        <Badge variant={variant}>
            {t(`purchase_rfq.supplier_status.${status}`)}
        </Badge>
    );
}

export const purchaseRfqColumns: ColumnDef<PurchaseRfq>[] = [
    financeColumn<PurchaseRfq>({
        id: 'number',
        label: {
            key: 'purchase_rfq.ui.column.number',
            fallback: 'RFQ Number',
        },
        accessorKey: 'number',
        mobile: 'title',
        identity: true,
        cell: (rfq) => (
            <div className="min-w-0">
                <div className="truncate font-medium text-foreground">
                    {rfq.number}
                </div>
                <div className="truncate text-xs text-muted-foreground">
                    {rfq.title}
                </div>
            </div>
        ),
    }),
    financeColumn<PurchaseRfq>({
        id: 'branch',
        label: {
            key: 'purchase_rfq.ui.column.branch',
            fallback: 'Branch',
        },
        accessorFn: (rfq) => rfq.branch?.name ?? '',
        mobile: 'detail',
        cell: (rfq) => rfq.branch?.name ?? '—',
    }),
    financeColumn<PurchaseRfq>({
        id: 'due_date',
        label: {
            key: 'purchase_rfq.ui.column.due_date',
            fallback: 'Due Date',
        },
        accessorKey: 'due_date',
        mobile: 'detail',
        cell: (rfq) => (
            <span className="text-xs whitespace-nowrap">
                {formatDate(rfq.due_date, { fallback: '—' })}
            </span>
        ),
    }),
    financeColumn<PurchaseRfq>({
        id: 'status',
        label: {
            key: 'purchase_rfq.ui.column.status',
            fallback: 'Status',
        },
        accessorKey: 'status',
        mobile: 'badge',
        cell: (rfq) => <PurchaseRfqStatusBadge status={rfq.status} />,
    }),
    financeColumn<PurchaseRfq>({
        id: 'items_count',
        label: {
            key: 'purchase_rfq.ui.column.items',
            fallback: 'Items',
        },
        accessorKey: 'items_count',
        mobile: 'detail',
        numeric: true,
        cell: (rfq) => (
            <span className="tabular-nums">
                {rfq.items_count ?? rfq.items?.length ?? 0}
            </span>
        ),
    }),
    financeColumn<PurchaseRfq>({
        id: 'suppliers_count',
        label: {
            key: 'purchase_rfq.ui.column.suppliers',
            fallback: 'Suppliers',
        },
        accessorKey: 'suppliers_count',
        mobile: 'detail',
        numeric: true,
        cell: (rfq) => (
            <span className="tabular-nums">
                {rfq.suppliers_count ?? rfq.suppliers?.length ?? 0}
            </span>
        ),
    }),
    financeActionsColumn<PurchaseRfq>(),
];
