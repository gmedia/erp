import { StatusBadgeLabel } from '@/components/common/StatusBadgeLabel';
import { ViewField } from '@/components/common/ViewField';
import {
    ViewModalItemsTable,
    type ViewModalItemsTableColumn,
} from '@/components/common/ViewModalItemsTable';
import { ViewModalShell } from '@/components/common/ViewModalShell';
import {
    createAmountFormatter,
    formatQuantity,
    type LabelTranslator,
} from '@/components/common/report-format-helpers';
import { useTranslation } from '@/contexts/i18n-context';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import { translateOr } from '@/utils/i18nFallback';
import React from 'react';

import { GoodsReceipt, type GoodsReceiptItem } from '@/types/goods-receipt';

interface GoodsReceiptViewModalProps {
    open: boolean;
    onClose: () => void;
    item: GoodsReceipt | null;
}

function createGoodsReceiptItemColumns(
    formatAmount: (value: string | number | null | undefined) => string,
    translate: LabelTranslator,
): ViewModalItemsTableColumn<GoodsReceiptItem>[] {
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
            key: 'quantity_received',
            header: translate('column.received_quantity', 'Qty Received'),
            align: 'right',
            render: (item) => formatQuantity(item.quantity_received),
        },
        {
            key: 'quantity_accepted',
            header: translate('column.accepted_quantity', 'Qty Accepted'),
            align: 'right',
            render: (item) => formatQuantity(item.quantity_accepted),
        },
        {
            key: 'quantity_rejected',
            header: translate('column.rejected_quantity', 'Qty Rejected'),
            align: 'right',
            render: (item) => formatQuantity(item.quantity_rejected),
        },
        {
            key: 'unit_price',
            header: translate('column.unit_price', 'Unit Price'),
            align: 'right',
            render: (item) => formatAmount(item.unit_price),
        },
    ];
}

export const GoodsReceiptViewModal = React.memo(
    ({ item, open, onClose }: GoodsReceiptViewModalProps) => {
        const { t } = useTranslation();
        const tr = (key: string, fallback: string) =>
            translateOr(t, key, fallback);

        if (!item) return null;

        const formatAmount = createAmountFormatter();
        const itemColumns = createGoodsReceiptItemColumns(formatAmount, tr);

        return (
            <ViewModalShell
                open={open}
                onClose={onClose}
                title={tr(
                    'page.goods_receipts.view_title',
                    'Goods Receipt Details',
                )}
                description={tr(
                    'page.goods_receipts.view_description',
                    'View GR summary and item lines',
                )}
                contentClassName="flex max-h-[90vh] max-w-[95vw] flex-col overflow-hidden sm:max-w-7xl"
            >
                <div className="min-h-0 flex-1 overflow-y-auto sm:pr-4">
                    <div className="space-y-6 py-2">
                        <div className="grid grid-cols-1 gap-6 sm:grid-cols-2">
                            <ViewField
                                label={tr('column.gr_number', 'GR Number')}
                                value={item.gr_number}
                            />
                            <ViewField
                                label={tr('column.po_number', 'PO Number')}
                                value={item.purchase_order?.po_number}
                            />
                            <ViewField
                                label={tr('column.supplier', 'Supplier')}
                                value={item.purchase_order?.supplier?.name}
                            />
                            <ViewField
                                label={tr('column.warehouse', 'Warehouse')}
                                value={item.warehouse?.name}
                            />
                            <ViewField
                                label={tr(
                                    'column.receipt_date',
                                    'Receipt Date',
                                )}
                                value={formatDateByRegionalSettings(
                                    item.receipt_date,
                                )}
                            />
                            <ViewField
                                label={tr(
                                    'column.supplier_delivery_note',
                                    'Supplier Delivery Note',
                                )}
                                value={item.supplier_delivery_note || '-'}
                            />
                            <ViewField
                                label={tr('column.status', 'Status')}
                                value={
                                    <StatusBadgeLabel status={item.status} />
                                }
                            />
                            <ViewField
                                label={tr('column.received_by', 'Received By')}
                                value={item.received_by?.name || '-'}
                            />
                            <ViewField
                                label={tr('column.notes', 'Notes')}
                                value={item.notes || '-'}
                            />
                        </div>

                        <ViewModalItemsTable
                            items={item.items}
                            columns={itemColumns}
                            minWidthClassName="min-w-[840px]"
                            title={tr('column.items', 'Items')}
                            getRowKey={(row) => row.id}
                        />
                    </div>
                </div>
            </ViewModalShell>
        );
    },
);
