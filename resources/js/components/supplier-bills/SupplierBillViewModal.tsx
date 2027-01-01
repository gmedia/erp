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
import { useTranslation } from '@/contexts/i18n-context';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import { translateOr } from '@/utils/i18nFallback';
import React from 'react';

import { SupplierBill, type SupplierBillItem } from '@/types/supplier-bill';

interface SupplierBillViewModalProps {
    open: boolean;
    onClose: () => void;
    item: SupplierBill | null;
}

function createSupplierBillItemColumns(
    formatAmount: (value: string | number | null | undefined) => string,
    translate: LabelTranslator,
): ViewModalItemsTableColumn<SupplierBillItem>[] {
    return [
        {
            key: 'description',
            header: translate('column.description', 'Description'),
            render: (item) => item.description || '-',
        },
        {
            key: 'account',
            header: translate('column.account', 'Account'),
            render: (item) => item.account_name || '-',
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
        ...createPricingColumns<SupplierBillItem>(formatAmount, translate),
    ];
}

export const SupplierBillViewModal = React.memo(
    ({ item, open, onClose }: SupplierBillViewModalProps) => {
        const { t } = useTranslation();
        const tr = (key: string, fallback: string) =>
            translateOr(t, key, fallback);

        if (!item) return null;

        const formatAmount = createAmountFormatter(item.currency);

        const itemColumns = createSupplierBillItemColumns(formatAmount, tr);

        return (
            <ViewModalShell
                open={open}
                onClose={onClose}
                title={tr(
                    'page.supplier_bills.view_title',
                    'Supplier Bill Details',
                )}
                description={tr(
                    'page.supplier_bills.view_description',
                    'View bill summary and items',
                )}
                contentClassName="sm:max-w-7xl"
            >
                <div className="min-h-0 flex-1 overflow-y-auto sm:pr-4">
                    <div className="space-y-6 py-2">
                        <div className="grid grid-cols-1 gap-6 sm:grid-cols-2">
                            <ViewField
                                label={tr('column.bill_number', 'Bill Number')}
                                value={item.bill_number}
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
                                label={tr('column.department', 'Department')}
                                value={item.department?.name}
                            />
                            <ViewField
                                label={tr('column.fiscal_year', 'Fiscal Year')}
                                value={item.fiscal_year?.name}
                            />
                            <ViewField
                                label={tr(
                                    'column.purchase_order',
                                    'Purchase Order',
                                )}
                                value={item.purchase_order?.po_number}
                            />
                            <ViewField
                                label={tr(
                                    'column.goods_receipt',
                                    'Goods Receipt',
                                )}
                                value={item.goods_receipt?.gr_number}
                            />
                            <ViewField
                                label={tr(
                                    'column.supplier_invoice_number',
                                    'Supplier Invoice Number',
                                )}
                                value={item.supplier_invoice_number}
                            />
                            <ViewField
                                label={tr(
                                    'column.supplier_invoice_date',
                                    'Supplier Invoice Date',
                                )}
                                value={formatDateByRegionalSettings(
                                    item.supplier_invoice_date,
                                )}
                            />
                            <ViewField
                                label={tr('column.bill_date', 'Bill Date')}
                                value={formatDateByRegionalSettings(
                                    item.bill_date,
                                )}
                            />
                            <ViewField
                                label={tr('column.due_date', 'Due Date')}
                                value={formatDateByRegionalSettings(
                                    item.due_date,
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
                                    <StatusBadgeLabel status={item.status} />
                                }
                            />
                            <ViewField
                                label={tr('column.subtotal', 'Subtotal')}
                                value={formatAmount(item.subtotal)}
                            />
                            <ViewField
                                label={tr('column.tax_amount', 'Tax Amount')}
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
                                label={tr('column.grand_total', 'Grand Total')}
                                value={formatAmount(item.grand_total)}
                            />
                            <ViewField
                                label={tr('column.amount_paid', 'Amount Paid')}
                                value={formatAmount(item.amount_paid)}
                            />
                            <ViewField
                                label={tr('column.amount_due', 'Amount Due')}
                                value={formatAmount(item.amount_due)}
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
            </ViewModalShell>
        );
    },
);
