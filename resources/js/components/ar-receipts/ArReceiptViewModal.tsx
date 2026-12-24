import { DocumentPdfActions } from '@/components/common/DocumentPdfActions';
import { StatusBadgeLabel } from '@/components/common/StatusBadgeLabel';
import { ViewField } from '@/components/common/ViewField';
import {
    ViewModalItemsTable,
    type ViewModalItemsTableColumn,
} from '@/components/common/ViewModalItemsTable';
import { ViewModalShell } from '@/components/common/ViewModalShell';
import { Badge } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/i18n-context';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import { FORMAT_LOCALE, formatDate } from '@/utils/formatters';
import React from 'react';

import {
    createAmountFormatter,
    type LabelTranslator,
} from '@/components/common/report-format-helpers';
import { ArReceipt, type ArReceiptAllocation } from '@/types/ar-receipt';

interface ArReceiptViewModalProps {
    open: boolean;
    onClose: () => void;
    item: ArReceipt | null;
}

function createArReceiptAllocationColumns(
    formatAmount: ReturnType<typeof createAmountFormatter>,
    translate: LabelTranslator,
): ViewModalItemsTableColumn<ArReceiptAllocation>[] {
    return [
        {
            key: 'invoice',
            header: translate(
                'form_fields.ar_receipts.column_invoice',
                'Invoice',
            ),
            render: (item) => item.invoice_number || '-',
        },
        {
            key: 'allocated_amount',
            header: translate(
                'form_fields.ar_receipts.column_allocated_amount',
                'Allocated Amount',
            ),
            align: 'right',
            render: (item) => formatAmount(item.allocated_amount),
        },
        {
            key: 'discount_given',
            header: translate(
                'form_fields.ar_receipts.column_discount_given',
                'Discount Given',
            ),
            align: 'right',
            render: (item) => formatAmount(item.discount_given),
        },
    ];
}

export const ArReceiptViewModal = React.memo(
    ({ item, open, onClose }: ArReceiptViewModalProps) => {
        const { t } = useTranslation();
        const tr = (key: string, fallback: string) => {
            const translated = t(key);
            return translated === key ? fallback : translated;
        };

        if (!item) return null;

        const formatAmount = createAmountFormatter(item.currency);

        const allocationColumns = createArReceiptAllocationColumns(
            formatAmount,
            tr,
        );

        const paymentMethodLabel = tr(
            `form_fields.ar_receipts.method_${item.payment_method}`,
            item.payment_method.replace(/_/g, ' '),
        );

        return (
            <ViewModalShell
                open={open}
                onClose={onClose}
                title={tr('page.ar_receipts.view_title', 'AR Receipt Details')}
                description={tr(
                    'page.ar_receipts.view_description',
                    'View receipt details and allocations',
                )}
                contentClassName="sm:max-w-7xl"
                footer={
                    <DocumentPdfActions
                        resource="ar-receipts"
                        ulid={item.ulid}
                        documentNumber={item.receipt_number}
                    />
                }
            >
                <div className="space-y-4 py-4">
                    <div className="grid grid-cols-2 gap-4">
                        <ViewField
                            label={tr(
                                'column.receipt_number',
                                'Receipt Number',
                            )}
                            value={item.receipt_number || '-'}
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
                            label={tr('column.fiscal_year', 'Fiscal Year')}
                            value={item.fiscal_year?.name || '-'}
                        />
                        <ViewField
                            label={tr('column.receipt_date', 'Receipt Date')}
                            value={formatDateByRegionalSettings(
                                item.receipt_date,
                                {
                                    locale: FORMAT_LOCALE,
                                },
                            )}
                        />
                        <ViewField
                            label={tr(
                                'column.payment_method',
                                'Payment Method',
                            )}
                            value={
                                <Badge variant="outline">
                                    {paymentMethodLabel}
                                </Badge>
                            }
                        />
                        <ViewField
                            label={tr('column.bank_account', 'Bank Account')}
                            value={item.bank_account?.name || '-'}
                        />
                        <ViewField
                            label={tr('column.currency', 'Currency')}
                            value={item.currency || '-'}
                        />
                        <ViewField
                            label={tr('column.status', 'Status')}
                            value={<StatusBadgeLabel status={item.status} />}
                        />
                        <ViewField
                            label={tr('column.total_amount', 'Total Amount')}
                            value={formatAmount(item.total_amount)}
                        />
                        <ViewField
                            label={tr(
                                'column.total_allocated',
                                'Total Allocated',
                            )}
                            value={formatAmount(item.total_allocated)}
                        />
                        <ViewField
                            label={tr(
                                'column.total_unallocated',
                                'Total Unallocated',
                            )}
                            value={formatAmount(item.total_unallocated)}
                        />
                        <ViewField
                            label={tr('column.reference', 'Reference')}
                            value={item.reference || '-'}
                        />
                    </div>

                    {item.notes && (
                        <ViewField
                            label={tr('column.notes', 'Notes')}
                            value={item.notes}
                        />
                    )}

                    {item.allocations && item.allocations.length > 0 && (
                        <div className="pt-4">
                            <ViewModalItemsTable
                                items={item.allocations}
                                columns={allocationColumns}
                                minWidthClassName="min-w-[860px]"
                                title={tr(
                                    'form_fields.ar_receipts.allocations_title',
                                    'Allocations',
                                )}
                                getRowKey={(row) => row.id}
                            />
                        </div>
                    )}

                    <div className="pt-4 text-sm text-muted-foreground">
                        <div>
                            {tr('column.created_by', 'Created By')}:{' '}
                            {item.created_by?.name || 'System'}
                        </div>
                        {item.confirmed_at && (
                            <div>
                                {t('page.ar_receipts.confirmed_by_on', {
                                    name: item.confirmed_by?.name || 'System',
                                    date: formatDate(item.confirmed_at),
                                })}
                            </div>
                        )}
                    </div>
                </div>
            </ViewModalShell>
        );
    },
);
