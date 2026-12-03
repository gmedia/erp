import { StatusBadgeLabel } from '@/components/common/StatusBadgeLabel';
import { ViewField } from '@/components/common/ViewField';
import {
    ViewModalItemsTable,
    type ViewModalItemsTableColumn,
} from '@/components/common/ViewModalItemsTable';
import { ViewModalShell } from '@/components/common/ViewModalShell';
import type { LabelTranslator } from '@/components/common/report-format-helpers';
import { Badge } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/i18n-context';
import { useViewModalDetail } from '@/hooks/useViewModalDetail';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import { translateOr } from '@/utils/i18nFallback';
import React from 'react';

import {
    type StockAdjustment,
    type StockAdjustmentItem,
} from '@/types/stock-adjustment';

interface StockAdjustmentViewModalProps {
    open: boolean;
    onClose: () => void;
    item: StockAdjustment | null;
}

function translateItemReason(
    reason: string | null | undefined,
    translate: LabelTranslator,
): string {
    if (!reason) return '-';

    if (reason === 'stocktake_result') {
        return translate(
            'form_fields.stock_adjustments.adjustment_type_stocktake_result',
            'Stocktake Result',
        );
    }

    return reason;
}

function createStockAdjustmentItemColumns(
    translate: LabelTranslator,
): ViewModalItemsTableColumn<StockAdjustmentItem>[] {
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
            key: 'quantity_before',
            header: translate('column.quantity_before', 'Qty Before'),
            align: 'right',
            render: (item) => item.quantity_before,
        },
        {
            key: 'quantity_adjusted',
            header: translate('column.quantity_adjusted', 'Qty Adjusted'),
            align: 'right',
            render: (item) => item.quantity_adjusted,
        },
        {
            key: 'quantity_after',
            header: translate('column.quantity_after', 'Qty After'),
            align: 'right',
            render: (item) => item.quantity_after,
        },
        {
            key: 'unit_cost',
            header: translate('column.unit_cost', 'Unit Cost'),
            align: 'right',
            render: (item) => item.unit_cost,
        },
        {
            key: 'total_cost',
            header: translate('column.total_cost', 'Total Cost'),
            align: 'right',
            render: (item) => item.total_cost,
        },
        {
            key: 'reason',
            header: translate('column.reason', 'Reason'),
            render: (item) => translateItemReason(item.reason, translate),
        },
    ];
}

export const StockAdjustmentViewModal = React.memo(
    ({ item, open, onClose }: StockAdjustmentViewModalProps) => {
        const { t } = useTranslation();
        const tr = (key: string, fallback: string) =>
            translateOr(t, key, fallback);
        const current = useViewModalDetail({
            endpoint: '/api/stock-adjustments',
            open,
            item,
        });

        if (!current) return null;

        const itemColumns = createStockAdjustmentItemColumns(tr);
        const adjustmentTypeLabel = tr(
            `form_fields.stock_adjustments.adjustment_type_${current.adjustment_type}`,
            current.adjustment_type,
        );

        return (
            <ViewModalShell
                open={open}
                onClose={onClose}
                title={tr(
                    'page.stock_adjustments.view_title',
                    'Stock Adjustment Details',
                )}
                description={t('common.view_details')}
                contentClassName="flex max-h-[90vh] max-w-[95vw] flex-col overflow-hidden sm:max-w-7xl"
            >
                <div className="min-h-0 flex-1 overflow-y-auto sm:pr-4">
                    <div className="space-y-6 py-4">
                        <div className="grid grid-cols-1 gap-6 sm:grid-cols-2">
                            <ViewField
                                label={tr(
                                    'column.adjustment_number',
                                    'Adjustment Number',
                                )}
                                value={current.adjustment_number}
                            />
                            <ViewField
                                label={tr('column.status', 'Status')}
                                value={
                                    <StatusBadgeLabel status={current.status} />
                                }
                            />
                            <ViewField
                                label={tr(
                                    'column.adjustment_type',
                                    'Adjustment Type',
                                )}
                                value={
                                    <Badge variant="outline">
                                        {adjustmentTypeLabel}
                                    </Badge>
                                }
                            />
                            <ViewField
                                label={tr('column.warehouse', 'Warehouse')}
                                value={current.warehouse?.name}
                            />
                            <ViewField
                                label={tr(
                                    'column.adjustment_date',
                                    'Adjustment Date',
                                )}
                                value={formatDateByRegionalSettings(
                                    current.adjustment_date,
                                )}
                            />
                            <ViewField
                                label={tr('column.stocktake', 'Stocktake')}
                                value={
                                    current.inventory_stocktake
                                        ?.stocktake_number || '-'
                                }
                            />
                            <ViewField
                                label={tr('column.notes', 'Notes')}
                                value={current.notes || '-'}
                            />
                        </div>

                        <ViewModalItemsTable
                            items={current.items}
                            columns={itemColumns}
                            minWidthClassName="min-w-[920px]"
                            title={tr('column.items', 'Items')}
                            getRowKey={(row) => row.id}
                        />
                    </div>
                </div>
            </ViewModalShell>
        );
    },
);
