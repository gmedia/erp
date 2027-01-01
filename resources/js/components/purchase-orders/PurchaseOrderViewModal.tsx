import { DocumentPdfActions } from '@/components/common/DocumentPdfActions';
import { SendDocumentEmail } from '@/components/common/SendDocumentEmail';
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
import { EntityDetailTabs } from '@/components/pipeline/EntityDetailTabs';
import { EntityStateActions } from '@/components/pipeline/EntityStateActions';
import { useTranslation } from '@/contexts/i18n-context';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import { useQueryClient } from '@tanstack/react-query';
import React from 'react';

import { PurchaseOrder, type PurchaseOrderItem } from '@/types/purchase-order';

interface PurchaseOrderViewModalProps {
    open: boolean;
    onClose: () => void;
    item: PurchaseOrder | null;
}

function createPurchaseOrderItemColumns(
    formatAmount: (value: string | number | null | undefined) => string,
    translate: LabelTranslator,
): ViewModalItemsTableColumn<PurchaseOrderItem>[] {
    return [
        {
            key: 'product',
            header: translate('column.product', 'Product'),
            render: (item) => item.product?.name || '-',
        },
        {
            key: 'unit',
            header: translate('column.unit', 'Unit'),
            render: (item) => item.unit?.name || '-',
        },
        {
            key: 'tax_rule',
            header: translate('supplier_bills.tax_rule', 'Tax Rule'),
            render: (item) =>
                item.tax_rule ? (
                    <div>
                        <div>{item.tax_rule.code}</div>
                        {item.dpp_amount && (
                            <div className="text-xs text-muted-foreground">
                                {translate('supplier_bills.dpp_amount', 'DPP')}:{' '}
                                {formatAmount(item.dpp_amount)}
                            </div>
                        )}
                    </div>
                ) : (
                    '-'
                ),
        },
        ...createPricingColumns<PurchaseOrderItem>(formatAmount, translate),
    ];
}

export const PurchaseOrderViewModal = React.memo(
    ({ item, open, onClose }: PurchaseOrderViewModalProps) => {
        const [timelineKey, setTimelineKey] = React.useState(() => Date.now());
        const queryClient = useQueryClient();
        const { t } = useTranslation();
        const tr = (key: string, fallback: string) => {
            const translated = t(key);
            return translated === key ? fallback : translated;
        };

        if (!item) return null;

        const formatAmount = createAmountFormatter(item.currency);

        const itemColumns = createPurchaseOrderItemColumns(formatAmount, tr);

        const handleStateChange = () => {
            setTimelineKey(Date.now());
            void queryClient.invalidateQueries({
                queryKey: ['purchase-orders'],
            });
        };

        return (
            <ViewModalShell
                open={open}
                onClose={onClose}
                title={tr(
                    'page.purchase_orders.view_title',
                    'Purchase Order Details',
                )}
                description={tr(
                    'page.purchase_orders.view_description',
                    'View PO summary and ordered items',
                )}
                contentClassName="sm:max-w-7xl"
                footerClassName="sm:flex-wrap sm:items-center"
                footer={
                    <>
                        <EntityStateActions
                            entityType="purchase_order"
                            entityId={item.ulid}
                            onStateChange={handleStateChange}
                        />
                        <SendDocumentEmail
                            resource="purchase-orders"
                            ulid={item.ulid}
                            documentNumber={item.po_number}
                            partyEmail={item.supplier?.email}
                        />
                        <DocumentPdfActions
                            resource="purchase-orders"
                            ulid={item.ulid}
                            documentNumber={item.po_number}
                        />
                    </>
                }
            >
                <EntityDetailTabs
                    entityType="purchase_order"
                    entityId={item.ulid}
                    timelineKey={timelineKey}
                >
                    <div className="min-h-0 flex-1 overflow-y-auto sm:pr-4">
                        <div className="space-y-6 py-2">
                            <div className="grid grid-cols-1 gap-6 sm:grid-cols-2">
                                <ViewField
                                    label={tr('column.po_number', 'PO Number')}
                                    value={item.po_number}
                                />
                                <ViewField
                                    label={tr('column.supplier', 'Supplier')}
                                    value={item.supplier?.name}
                                />
                                <ViewField
                                    label={tr('column.warehouse', 'Warehouse')}
                                    value={item.warehouse?.name}
                                />
                                <ViewField
                                    label={tr(
                                        'column.order_date',
                                        'Order Date',
                                    )}
                                    value={formatDateByRegionalSettings(
                                        item.order_date,
                                    )}
                                />
                                <ViewField
                                    label={tr(
                                        'column.expected_delivery',
                                        'Expected Delivery',
                                    )}
                                    value={formatDateByRegionalSettings(
                                        item.expected_delivery_date,
                                    )}
                                />
                                <ViewField
                                    label={tr(
                                        'column.payment_terms',
                                        'Payment Terms',
                                    )}
                                    value={item.payment_terms}
                                />
                                <ViewField
                                    label={tr('column.currency', 'Currency')}
                                    value={item.currency}
                                />
                                <ViewField
                                    label={tr('column.status', 'Status')}
                                    value={
                                        <StatusBadgeLabel
                                            status={item.status}
                                        />
                                    }
                                />
                                <ViewField
                                    label={tr('column.subtotal', 'Subtotal')}
                                    value={formatAmount(item.subtotal)}
                                />
                                <ViewField
                                    label={tr(
                                        'column.tax_amount',
                                        'Tax Amount',
                                    )}
                                    value={formatAmount(item.tax_amount)}
                                />
                                <ViewField
                                    label={tr(
                                        'column.discount_amount',
                                        'Discount Amount',
                                    )}
                                    value={formatAmount(item.discount_amount)}
                                />
                                <ViewField
                                    label={tr(
                                        'column.grand_total',
                                        'Grand Total',
                                    )}
                                    value={formatAmount(item.grand_total)}
                                />
                                <ViewField
                                    label={tr(
                                        'column.shipping_address',
                                        'Shipping Address',
                                    )}
                                    value={item.shipping_address || '-'}
                                />
                                <ViewField
                                    label={tr('column.notes', 'Notes')}
                                    value={item.notes || '-'}
                                />
                            </div>

                            <ViewModalItemsTable
                                items={item.items}
                                columns={itemColumns}
                                minWidthClassName="min-w-[860px]"
                                title={tr('column.items', 'Items')}
                                getRowKey={(row) => row.id}
                            />
                        </div>
                    </div>
                </EntityDetailTabs>
            </ViewModalShell>
        );
    },
);
