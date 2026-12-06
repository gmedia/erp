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

function createSalesOrderItemColumns(
    formatAmount: ReturnType<typeof createAmountFormatter>,
    translate: LabelTranslator,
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

        if (!item) return null;

        const formatAmount = createAmountFormatter(item.currency);
        const itemColumns = createSalesOrderItemColumns(formatAmount, tr);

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
                contentClassName="flex max-h-[90vh] max-w-[95vw] flex-col overflow-hidden sm:max-w-7xl"
            >
                <div className="space-y-4 py-4">
                    <div className="grid grid-cols-2 gap-4">
                        <ViewField
                            label={tr('column.order_number', 'Order Number')}
                            value={item.order_number || '-'}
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
                            label={tr('column.order_date', 'Order Date')}
                            value={formatDateByRegionalSettings(
                                item.order_date,
                                {
                                    locale: FORMAT_LOCALE,
                                },
                            )}
                        />
                        <ViewField
                            label={tr('column.billing_mode', 'Billing Mode')}
                            value={tr(
                                `column.billing_mode_${item.billing_mode}`,
                                item.billing_mode,
                            )}
                        />
                        <ViewField
                            label={tr('column.status', 'Status')}
                            value={<StatusBadgeLabel status={item.status} />}
                        />
                        <ViewField
                            label={tr('column.grand_total', 'Grand Total')}
                            value={formatAmount(item.grand_total)}
                        />
                        <ViewField
                            label={tr('column.billed_amount', 'Billed Amount')}
                            value={formatAmount(item.billed_amount)}
                        />
                    </div>

                    <ViewModalItemsTable
                        items={item.items ?? []}
                        columns={itemColumns}
                        minWidthClassName="min-w-[860px]"
                        title={tr(
                            'form_fields.sales_orders.items_title',
                            'Order Items',
                        )}
                    />

                    {item.billing_mode === 'milestone' ? (
                        <SalesOrderMilestoneBillingList
                            salesOrder={item}
                            formatAmount={formatAmount}
                        />
                    ) : null}
                </div>
            </ViewModalShell>
        );
    },
);

SalesOrderViewModal.displayName = 'SalesOrderViewModal';
