import { type LabelTranslator } from '@/components/common/report-format-helpers';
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
import { FORMAT_LOCALE } from '@/utils/formatters';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import React from 'react';

import { ApPayment, type ApPaymentAllocation } from '@/types/ap-payment';

interface ApPaymentViewModalProps {
    open: boolean;
    onClose: () => void;
    item: ApPayment | null;
}

type FormatValueInput = string | number | null | undefined;

function createApPaymentAllocationColumns(
    formatAmount: (value: FormatValueInput) => string,
    translate: LabelTranslator,
): ViewModalItemsTableColumn<ApPaymentAllocation>[] {
    return [
        {
            key: 'bill_number',
            header: translate(
                'form_fields.ap_payments.column_bill_number',
                'Bill Number',
            ),
            render: (item) => item.bill_number || '-',
        },
        {
            key: 'allocated_amount',
            header: translate(
                'form_fields.ap_payments.column_allocated_amount',
                'Allocated Amount',
            ),
            align: 'right',
            render: (item) => formatAmount(item.allocated_amount),
        },
        {
            key: 'discount_taken',
            header: translate(
                'form_fields.ap_payments.column_discount_taken',
                'Discount Taken',
            ),
            align: 'right',
            render: (item) => formatAmount(item.discount_taken),
        },
        {
            key: 'notes',
            header: translate('column.notes', 'Notes'),
            render: (item) => item.notes || '-',
        },
    ];
}

export const ApPaymentViewModal = React.memo(
    ({ item, open, onClose }: ApPaymentViewModalProps) => {
        const { t } = useTranslation();
        const tr = (key: string, fallback: string) => {
            const translated = t(key);
            return translated === key ? fallback : translated;
        };

        if (!item) return null;

        const formatAmount = (value: FormatValueInput) =>
            formatCurrencyByRegionalSettings(value ?? 0, {
                locale: FORMAT_LOCALE,
                currency: item.currency || undefined,
                minimumFractionDigits: 0,
                maximumFractionDigits: 2,
            });

        const allocationColumns = createApPaymentAllocationColumns(
            formatAmount,
            tr,
        );

        const paymentMethodLabel = tr(
            `form_fields.ap_payments.method_${item.payment_method}`,
            item.payment_method.replace(/_/g, ' '),
        );

        return (
            <ViewModalShell
                open={open}
                onClose={onClose}
                title={tr('page.ap_payments.view_title', 'AP Payment Details')}
                description={tr(
                    'page.ap_payments.view_description',
                    'View payment summary and allocations',
                )}
                contentClassName="flex max-h-[90vh] max-w-[95vw] flex-col overflow-hidden sm:max-w-7xl"
            >
                <div className="min-h-0 flex-1 overflow-y-auto sm:pr-4">
                    <div className="space-y-6 py-2">
                        <div className="grid grid-cols-1 gap-6 sm:grid-cols-2">
                            <ViewField
                                label={tr(
                                    'column.payment_number',
                                    'Payment Number',
                                )}
                                value={item.payment_number}
                            />
                            <ViewField
                                label={tr('column.supplier', 'Supplier')}
                                value={item.supplier?.name}
                            />
                            <ViewField
                                label={tr('column.branch', 'Branch')}
                                value={item.branch?.name}
                            />
                            <ViewField
                                label={tr('column.fiscal_year', 'Fiscal Year')}
                                value={item.fiscal_year?.name}
                            />
                            <ViewField
                                label={tr(
                                    'column.payment_date',
                                    'Payment Date',
                                )}
                                value={formatDateByRegionalSettings(
                                    item.payment_date,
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
                                label={tr(
                                    'column.bank_account',
                                    'Bank Account',
                                )}
                                value={item.bank_account?.name}
                            />
                            <ViewField
                                label={tr('column.currency', 'Currency')}
                                value={item.currency}
                            />
                            <ViewField
                                label={tr(
                                    'column.total_amount',
                                    'Total Amount',
                                )}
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
                                value={item.reference}
                            />
                            <ViewField
                                label={tr('column.status', 'Status')}
                                value={
                                    <StatusBadgeLabel status={item.status} />
                                }
                            />
                            <ViewField
                                label={tr('column.notes', 'Notes')}
                                value={item.notes || '-'}
                            />
                        </div>

                        <ViewModalItemsTable
                            items={item.allocations}
                            columns={allocationColumns}
                            minWidthClassName="min-w-[600px]"
                            title={tr(
                                'form_fields.ap_payments.allocations_title',
                                'Allocations',
                            )}
                            getRowKey={(row) => row.id}
                        />
                    </div>
                </div>
            </ViewModalShell>
        );
    },
);
