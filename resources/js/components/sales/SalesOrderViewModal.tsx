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
    createPricingColumns,
    formatQuantity,
    type LabelTranslator,
} from '@/components/common/report-format-helpers';
import { SalesOrderMilestoneBillingList } from '@/components/sales/SalesOrderMilestoneBillingList';
import { useTranslation } from '@/contexts/i18n-context';
import { type SalesOrder, type SalesOrderItem } from '@/types/sales-order';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import { FORMAT_LOCALE } from '@/utils/formatters';
import React from 'react';

interface SalesOrderViewModalProps {
    open: boolean;
    onClose: () => void;
    item: SalesOrder | null;
}

function hasShortage(item: SalesOrderItem): boolean {
    return Number(item.shortage_quantity ?? 0) > 0;
}

function renderShortage(item: SalesOrderItem) {
    if (!hasShortage(item)) {
        return '-';
    }

    const quantity = formatQuantity(item.shortage_quantity);

    return (
        <span className="font-medium text-warning tabular-nums">
            {item.unit_label ? `${quantity} ${item.unit_label}` : quantity}
        </span>
    );
}

function createSalesOrderItemColumns(
    formatAmount: ReturnType<typeof createAmountFormatter>,
    translate: LabelTranslator,
    showShortage: boolean,
): ViewModalItemsTableColumn<SalesOrderItem>[] {
    return [
        {
            key: 'item_type',
            header: translate('column.item_type', 'Item Type'),
            render: (item) =>
                translate(`column.item_type_${item.item_type}`, item.item_type),
        },
        {
            key: 'description',
            header: translate('column.description', 'Description'),
            render: (item) => item.description || '-',
        },
        {
            key: 'billed_quantity',
            header: translate('column.billed_quantity', 'Billed Qty'),
            render: (item) => item.billed_quantity,
        },
        ...(showShortage
            ? [
                  {
                      key: 'shortage_quantity',
                      header: translate(
                          'sales_backorder.ui.shortage',
                          'Shortage',
                      ),
                      align: 'right' as const,
                      render: renderShortage,
                  },
              ]
            : []),
        ...createPricingColumns<SalesOrderItem>(formatAmount, translate),
    ];
}

export const SalesOrderViewModal = React.memo(
    ({ item, open, onClose }: SalesOrderViewModalProps) => {
        const { t } = useTranslation();
        const tr = (key: string, fallback: string) => {
            const translated = t(key);

            return translated === key ? fallback : translated;
        };
        const [liveOrder, setLiveOrder] = React.useState<SalesOrder | null>(
            item,
        );

        React.useEffect(() => {
            setLiveOrder(item);
        }, [item]);

        if (!liveOrder) return null;

        const order = liveOrder;
        const formatAmount = createAmountFormatter(order.currency);
        const itemColumns = createSalesOrderItemColumns(
            formatAmount,
            tr,
            (order.items ?? []).some(hasShortage),
        );

        return (
            <ViewModalShell
                open={open}
                onClose={onClose}
                title={tr(
                    'page.sales_orders.view_title',
                    'Sales Order Details',
                )}
                description={tr(
                    'page.sales_orders.view_description',
                    'View order details, items, and billing',
                )}
                contentClassName="sm:max-w-7xl"
                footer={
                    <DocumentPdfActions
                        resource="sales-orders"
                        ulid={order.ulid}
                        documentNumber={order.order_number}
                    />
                }
            >
                <div className="space-y-4 py-4">
                    <div className="grid grid-cols-2 gap-4">
                        <ViewField
                            label={tr('column.order_number', 'Order Number')}
                            value={order.order_number || '-'}
                        />
                        <ViewField
                            label={tr('column.customer', 'Customer')}
                            value={order.customer?.name || '-'}
                        />
                        <ViewField
                            label={tr('column.branch', 'Branch')}
                            value={order.branch?.name || '-'}
                        />
                        <ViewField
                            label={tr('column.order_date', 'Order Date')}
                            value={formatDateByRegionalSettings(
                                order.order_date,
                                {
                                    locale: FORMAT_LOCALE,
                                },
                            )}
                        />
                        <ViewField
                            label={tr('column.billing_mode', 'Billing Mode')}
                            value={tr(
                                `column.billing_mode_${order.billing_mode}`,
                                order.billing_mode,
                            )}
                        />
                        <ViewField
                            label={tr('column.status', 'Status')}
                            value={<StatusBadgeLabel status={order.status} />}
                        />
                        <ViewField
                            label={tr('column.grand_total', 'Grand Total')}
                            value={formatAmount(order.grand_total)}
                        />
                        <ViewField
                            label={tr('column.billed_amount', 'Billed Amount')}
                            value={formatAmount(order.billed_amount)}
                        />
                    </div>

                    <ViewModalItemsTable
                        items={order.items ?? []}
                        columns={itemColumns}
                        minWidthClassName="min-w-[860px]"
                        title={tr(
                            'form_fields.sales_orders.items_title',
                            'Order Items',
                        )}
                    />

                    {order.billing_mode === 'milestone' ? (
                        <SalesOrderMilestoneBillingList
                            salesOrder={order}
                            formatAmount={formatAmount}
                            onOrderUpdate={setLiveOrder}
                        />
                    ) : null}
                </div>
            </ViewModalShell>
        );
    },
);

SalesOrderViewModal.displayName = 'SalesOrderViewModal';
