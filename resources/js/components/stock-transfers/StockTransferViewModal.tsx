import { StatusBadgeLabel } from '@/components/common/StatusBadgeLabel';
import { ViewField } from '@/components/common/ViewField';
import {
    ViewModalItemsTable,
    type ViewModalItemsTableColumn,
} from '@/components/common/ViewModalItemsTable';
import { ViewModalShell } from '@/components/common/ViewModalShell';
import type { LabelTranslator } from '@/components/common/report-format-helpers';
import { useTranslation } from '@/contexts/i18n-context';
import { useViewModalDetail } from '@/hooks/useViewModalDetail';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import { translateOr } from '@/utils/i18nFallback';
import React from 'react';

import {
    type StockTransfer,
    type StockTransferItem,
} from '@/types/stock-transfer';

interface StockTransferViewModalProps {
    open: boolean;
    onClose: () => void;
    item: StockTransfer | null;
}

function createStockTransferItemColumns(
    translate: LabelTranslator,
): ViewModalItemsTableColumn<StockTransferItem>[] {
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
            key: 'quantity',
            header: translate('column.qty', 'Qty'),
            align: 'right',
            render: (item) => item.quantity,
        },
        {
            key: 'quantity_received',
            header: translate('column.received_quantity', 'Qty Received'),
            align: 'right',
            render: (item) => item.quantity_received,
        },
        {
            key: 'unit_cost',
            header: translate('column.unit_cost', 'Unit Cost'),
            align: 'right',
            render: (item) => item.unit_cost,
        },
        {
            key: 'notes',
            header: translate('column.notes', 'Notes'),
            render: (item) => item.notes || '-',
        },
    ];
}

export const StockTransferViewModal = React.memo(
    ({ item, open, onClose }: StockTransferViewModalProps) => {
        const { t } = useTranslation();
        const tr = (key: string, fallback: string) =>
            translateOr(t, key, fallback);
        const current = useViewModalDetail({
            endpoint: '/api/stock-transfers',
            open,
            item,
        });

        if (!current) return null;

        const itemColumns = createStockTransferItemColumns(tr);

        return (
            <ViewModalShell
                open={open}
                onClose={onClose}
                title={tr(
                    'page.stock_transfers.view_title',
                    'Stock Transfer Details',
                )}
                description={t('common.view_details')}
                contentClassName="flex max-h-[90vh] max-w-[95vw] flex-col overflow-hidden sm:max-w-7xl"
            >
                <div className="min-h-0 flex-1 overflow-y-auto sm:pr-4">
                    <div className="space-y-6 py-4">
                        <div className="grid grid-cols-1 gap-6 sm:grid-cols-2">
                            <ViewField
                                label={tr(
                                    'column.transfer_number',
                                    'Transfer Number',
                                )}
                                value={current.transfer_number}
                            />
                            <ViewField
                                label={tr('column.status', 'Status')}
                                value={
                                    <StatusBadgeLabel status={current.status} />
                                }
                            />
                            <ViewField
                                label={tr(
                                    'column.from_warehouse',
                                    'From Warehouse',
                                )}
                                value={current.from_warehouse?.name}
                            />
                            <ViewField
                                label={tr(
                                    'column.to_warehouse',
                                    'To Warehouse',
                                )}
                                value={current.to_warehouse?.name}
                            />
                            <ViewField
                                label={tr(
                                    'column.transfer_date',
                                    'Transfer Date',
                                )}
                                value={formatDateByRegionalSettings(
                                    current.transfer_date,
                                )}
                            />
                            <ViewField
                                label={tr(
                                    'column.expected_arrival',
                                    'Expected Arrival',
                                )}
                                value={formatDateByRegionalSettings(
                                    current.expected_arrival_date,
                                )}
                            />
                            <ViewField
                                label={tr(
                                    'column.requested_by',
                                    'Requested By',
                                )}
                                value={current.requested_by?.name || '-'}
                            />
                            <ViewField
                                label={tr('column.notes', 'Notes')}
                                value={current.notes || '-'}
                            />
                        </div>

                        <ViewModalItemsTable
                            items={current.items}
                            columns={itemColumns}
                            minWidthClassName="min-w-[760px]"
                            title={tr('column.items', 'Items')}
                            getRowKey={(row) => row.id}
                        />
                    </div>
                </div>
            </ViewModalShell>
        );
    },
);
