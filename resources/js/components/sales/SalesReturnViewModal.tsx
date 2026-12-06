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
import { type SalesReturn, type SalesReturnItem } from '@/types/sales-return';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import { FORMAT_LOCALE } from '@/utils/formatters';
import React from 'react';

interface SalesReturnViewModalProps {
    open: boolean;
    onClose: () => void;
    item: SalesReturn | null;
}

function createSalesReturnItemColumns(
    formatAmount: ReturnType<typeof createAmountFormatter>,
    translate: LabelTranslator,
): ViewModalItemsTableColumn<SalesReturnItem>[] {
    return [
        {
            key: 'product',
            header: translate('column.product', 'Product'),
            render: (item) => item.product?.name || '-',
        },
        {
            key: 'quantity',
            header: translate('column.return_qty', 'Return Qty'),
            render: (item) => item.quantity,
        },
        {
            key: 'unit_price',
            header: translate('column.unit_price', 'Unit Price'),
            render: (item) => formatAmount(item.unit_price),
        },
        {
            key: 'cogs_amount',
            header: translate('column.cogs_amount', 'COGS'),
            render: (item) => formatAmount(item.cogs_amount),
        },
        {
            key: 'line_total',
            header: translate('column.line_total', 'Line Total'),
            render: (item) => formatAmount(item.line_total),
        },
    ];
}

function headerFields(
    item: SalesReturn,
    tr: LabelTranslator,
): { key: string; label: string; value: React.ReactNode }[] {
    return [
        {
            key: 'return_number',
            label: tr('column.sales_return_number', 'Return Number'),
            value: item.return_number || '-',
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
            key: 'delivery_order',
            label: tr('column.delivery_number', 'Delivery Number'),
            value: item.delivery_order?.delivery_number || '-',
        },
        {
            key: 'warehouse',
            label: tr('column.warehouse', 'Warehouse'),
            value: item.warehouse?.name || '-',
        },
        {
            key: 'reason',
            label: tr('form_fields.sales_returns.reason', 'Reason'),
            value: item.reason || '-',
        },
        {
            key: 'notes',
            label: tr('form_fields.sales_returns.notes', 'Notes'),
            value: item.notes || '-',
        },
        {
            key: 'return_date',
            label: tr('column.return_date', 'Return Date'),
            value: formatDateByRegionalSettings(item.return_date, {
                locale: FORMAT_LOCALE,
            }),
        },
        {
            key: 'status',
            label: tr('column.status', 'Status'),
            value: <StatusBadgeLabel status={item.status} />,
        },
        {
            key: 'credit_note',
            label: tr('column.credit_note', 'Credit Note'),
            value: item.credit_note?.credit_note_number || '-',
        },
        {
            key: 'tax_invoice',
            label: tr('column.nota_retur', 'Nota Retur'),
            value: item.tax_invoice?.tax_invoice_number || '-',
        },
    ];
}

export const SalesReturnViewModal = React.memo(
    ({ item, open, onClose }: SalesReturnViewModalProps) => {
        const { t } = useTranslation();
        const tr = (key: string, fallback: string) => {
            const translated = t(key);
            return translated === key ? fallback : translated;
        };

        if (!item) return null;

        const formatAmount = createAmountFormatter('IDR');
        const itemColumns = createSalesReturnItemColumns(formatAmount, tr);

        return (
            <ViewModalShell
                open={open}
                onClose={onClose}
                title={tr(
                    'page.sales_returns.view_title',
                    'Sales Return Details',
                )}
                description={tr(
                    'page.sales_returns.view_description',
                    'View returned items, credit note, and nota retur',
                )}
                contentClassName="flex max-h-[90vh] max-w-[95vw] flex-col overflow-hidden sm:max-w-5xl"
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
                        <ViewField
                            label={tr('column.subtotal', 'Subtotal')}
                            value={formatAmount(item.subtotal)}
                        />
                        <ViewField
                            label={tr('column.tax_amount', 'Tax')}
                            value={formatAmount(item.tax_amount)}
                        />
                        <ViewField
                            label={tr('column.grand_total', 'Grand Total')}
                            value={formatAmount(item.grand_total)}
                        />
                    </div>

                    <ViewModalItemsTable
                        items={item.items ?? []}
                        columns={itemColumns}
                        minWidthClassName="min-w-[640px]"
                        title={tr(
                            'form_fields.sales_returns.items_title',
                            'Returned Items',
                        )}
                    />
                </div>
            </ViewModalShell>
        );
    },
);

SalesReturnViewModal.displayName = 'SalesReturnViewModal';
