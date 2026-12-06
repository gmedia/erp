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
            render: (item) => item.quantity_delivered,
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
                contentClassName="flex max-h-[90vh] max-w-[95vw] flex-col overflow-hidden sm:max-w-5xl"
            >
                <div className="space-y-4 py-4">
                    <div className="grid grid-cols-2 gap-4">
                        <ViewField
                            label={tr(
                                'column.delivery_number',
                                'Delivery Number',
                            )}
                            value={item.delivery_number || '-'}
                        />
                        <ViewField
                            label={tr('column.customer', 'Customer')}
                            value={item.customer?.name || '-'}
                        />
                        <ViewField
                            label={tr('column.branch', 'Branch')}
                            value={item.branch?.name || '-'}
                        />
                        <ViewField
                            label={tr('column.warehouse', 'Warehouse')}
                            value={item.warehouse?.name || '-'}
                        />
                        <ViewField
                            label={tr('column.delivery_date', 'Delivery Date')}
                            value={formatDateByRegionalSettings(
                                item.delivery_date,
                                { locale: FORMAT_LOCALE },
                            )}
                        />
                        <ViewField
                            label={tr('column.status', 'Status')}
                            value={<StatusBadgeLabel status={item.status} />}
                        />
                        <ViewField
                            label={tr('column.journal_entry', 'COGS Journal')}
                            value={item.journal_entry?.entry_number || '-'}
                        />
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
