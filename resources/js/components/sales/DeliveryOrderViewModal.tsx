import { DocumentPdfActions } from '@/components/common/DocumentPdfActions';
import { StatusBadgeLabel } from '@/components/common/StatusBadgeLabel';
import { ViewField } from '@/components/common/ViewField';
import {
    ViewModalItemsTable,
    type ViewModalItemsTableColumn,
} from '@/components/common/ViewModalItemsTable';
import { ViewModalShell } from '@/components/common/ViewModalShell';
import {
    createAmountFormatter,
    type LabelTranslator,
} from '@/components/common/report-format-helpers';
import { useTranslation } from '@/contexts/i18n-context';
import {
    type DeliveryOrder,
    type DeliveryOrderItem,
} from '@/types/delivery-order';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import { FORMAT_LOCALE } from '@/utils/formatters';
import React from 'react';

interface DeliveryOrderViewModalProps {
    open: boolean;
    onClose: () => void;
    item: DeliveryOrder | null;
}

function createDeliveryOrderItemColumns(
    formatAmount: ReturnType<typeof createAmountFormatter>,
    translate: LabelTranslator,
): ViewModalItemsTableColumn<DeliveryOrderItem>[] {
    return [
        {
            key: 'product',
            header: translate('column.product', 'Product'),
            render: (item) => item.product?.name || '-',
        },
        {
            key: 'quantity_delivered',
            header: translate('column.quantity_delivered', 'Delivered Qty'),
            render: (item) =>
                `${item.quantity_delivered} ${item.unit?.name ?? ''}`.trim(),
        },
        {
            key: 'unit_cost',
            header: translate('column.unit_cost', 'Unit Cost'),
            render: (item) => formatAmount(item.unit_cost),
        },
        {
            key: 'cogs_amount',
            header: translate('column.cogs_amount', 'COGS'),
            render: (item) => formatAmount(item.cogs_amount),
        },
    ];
}

function headerFields(
    item: DeliveryOrder,
    tr: LabelTranslator,
): { key: string; label: string; value: React.ReactNode }[] {
    return [
        {
            key: 'delivery_number',
            label: tr('column.delivery_number', 'Delivery Number'),
            value: item.delivery_number || '-',
        },
        {
            key: 'customer',
            label: tr('column.customer', 'Customer'),
            value: item.customer?.name || '-',
        },
        {
            key: 'branch',
            label: tr('column.branch', 'Branch'),
            value: item.branch?.name || '-',
        },
        {
            key: 'warehouse',
            label: tr('column.warehouse', 'Warehouse'),
            value: item.warehouse?.name || '-',
        },
        {
            key: 'delivery_date',
            label: tr('column.delivery_date', 'Delivery Date'),
            value: formatDateByRegionalSettings(item.delivery_date, {
                locale: FORMAT_LOCALE,
            }),
        },
        {
            key: 'status',
            label: tr('column.status', 'Status'),
            value: <StatusBadgeLabel status={item.status} />,
        },
        {
            key: 'journal_entry',
            label: tr('column.journal_entry', 'COGS Journal'),
            value: item.journal_entry?.entry_number || '-',
        },
    ];
}

export const DeliveryOrderViewModal = React.memo(
    ({ item, open, onClose }: DeliveryOrderViewModalProps) => {
        const { t } = useTranslation();
        const tr = (key: string, fallback: string) => {
            const translated = t(key);
            return translated === key ? fallback : translated;
        };

        if (!item) return null;

        const formatAmount = createAmountFormatter('IDR');
        const itemColumns = createDeliveryOrderItemColumns(formatAmount, tr);

        return (
            <ViewModalShell
                open={open}
                onClose={onClose}
                title={tr(
                    'page.delivery_orders.view_title',
                    'Delivery Order Details',
                )}
                description={tr(
                    'page.delivery_orders.view_description',
                    'View delivery order details, stock issue, and COGS',
                )}
                contentClassName="sm:max-w-5xl"
                footer={
                    <DocumentPdfActions
                        resource="delivery-orders"
                        ulid={item.ulid}
                        documentNumber={item.delivery_number}
                    />
                }
            >
                <div className="space-y-4 py-4">
                    <div className="grid grid-cols-2 gap-4">
                        {headerFields(item, tr).map((field) => (
                            <ViewField
                                key={field.key}
                                label={field.label}
                                value={field.value}
                            />
                        ))}
                    </div>

                    <ViewModalItemsTable
                        items={item.items ?? []}
                        columns={itemColumns}
                        minWidthClassName="min-w-[640px]"
                        title={tr(
                            'form_fields.delivery_orders.items_title',
                            'Delivery Items',
                        )}
                    />
                </div>
            </ViewModalShell>
        );
    },
);

DeliveryOrderViewModal.displayName = 'DeliveryOrderViewModal';
