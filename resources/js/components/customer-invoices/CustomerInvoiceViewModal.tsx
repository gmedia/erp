import { DocumentAttachmentSection } from '@/components/common/DocumentAttachmentSection';
import { DocumentPdfActions } from '@/components/common/DocumentPdfActions';
import { SendDocumentEmail } from '@/components/common/SendDocumentEmail';
import { StatusBadgeLabel } from '@/components/common/StatusBadgeLabel';
import { ViewField } from '@/components/common/ViewField';
import {
    ViewModalItemsTable,
    type ViewModalItemsTableColumn,
} from '@/components/common/ViewModalItemsTable';
import { ViewModalShell } from '@/components/common/ViewModalShell';
import { useTranslation } from '@/contexts/i18n-context';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import { FORMAT_LOCALE } from '@/utils/formatters';
import React from 'react';

import { InvoiceReminderHistory } from './InvoiceReminderHistory';

import {
    createAmountFormatter,
    createPricingColumns,
    type LabelTranslator,
} from '@/components/common/report-format-helpers';
import {
    CustomerInvoice,
    type CustomerInvoiceItem,
} from '@/types/customer-invoice';

interface CustomerInvoiceViewModalProps {
    open: boolean;
    onClose: () => void;
    item: CustomerInvoice | null;
}

function createCustomerInvoiceItemColumns(
    formatAmount: ReturnType<typeof createAmountFormatter>,
    translate: LabelTranslator,
): ViewModalItemsTableColumn<CustomerInvoiceItem>[] {
    return [
        {
            key: 'product',
            header: translate('column.product', 'Product'),
            render: (item) => item.product?.name || '-',
        },
        {
            key: 'account',
            header: translate('column.account', 'Account'),
            render: (item) => item.account_name || '-',
        },
        {
            key: 'description',
            header: translate('column.description', 'Description'),
            render: (item) => item.description || '-',
        },
        {
            key: 'tax_rule',
            header: translate('customer_invoices.tax_rule', 'Tax Rule'),
            render: (item) =>
                item.tax_rule ? (
                    <div>
                        <div>{item.tax_rule.code}</div>
                        {item.dpp_amount && (
                            <div className="text-xs text-muted-foreground">
                                {translate(
                                    'customer_invoices.dpp_amount',
                                    'DPP',
                                )}
                                : {formatAmount(item.dpp_amount)}
                            </div>
                        )}
                        {item.tax_amount && (
                            <div className="text-xs text-muted-foreground">
                                {translate(
                                    'customer_invoices.tax_amount',
                                    'Tax Amount',
                                )}
                                : {formatAmount(item.tax_amount)}
                            </div>
                        )}
                    </div>
                ) : (
                    '-'
                ),
        },
        ...createPricingColumns<CustomerInvoiceItem>(formatAmount, translate),
    ];
}

export const CustomerInvoiceViewModal = React.memo(
    ({ item, open, onClose }: CustomerInvoiceViewModalProps) => {
        const { t } = useTranslation();
        const tr = (key: string, fallback: string) => {
            const translated = t(key);
            return translated === key ? fallback : translated;
        };

        if (!item) return null;

        const formatAmount = createAmountFormatter(item.currency);

        const itemColumns = createCustomerInvoiceItemColumns(formatAmount, tr);

        return (
            <ViewModalShell
                open={open}
                onClose={onClose}
                title={tr(
                    'page.customer_invoices.view_title',
                    'Customer Invoice Details',
                )}
                description={tr(
                    'page.customer_invoices.view_description',
                    'View invoice details and items',
                )}
                contentClassName="sm:max-w-7xl"
                footerClassName="sm:flex-wrap sm:items-center"
                footer={
                    <>
                        <SendDocumentEmail
                            resource="customer-invoices"
                            ulid={item.ulid}
                            documentNumber={item.invoice_number}
                            partyEmail={item.customer?.email}
                        />
                        <DocumentPdfActions
                            resource="customer-invoices"
                            ulid={item.ulid}
                            documentNumber={item.invoice_number}
                        />
                    </>
                }
            >
                <div className="space-y-4 py-4">
                    <div className="grid grid-cols-2 gap-4">
                        <ViewField
                            label={tr(
                                'column.invoice_number',
                                'Invoice Number',
                            )}
                            value={item.invoice_number || '-'}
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
                            label={t(
                                'form_fields.customer_invoices.department',
                            )}
                            value={item.department?.name || '-'}
                        />
                        <ViewField
                            label={tr('column.fiscal_year', 'Fiscal Year')}
                            value={item.fiscal_year?.name || '-'}
                        />
                        <ViewField
                            label={tr('column.invoice_date', 'Invoice Date')}
                            value={formatDateByRegionalSettings(
                                item.invoice_date,
                                {
                                    locale: FORMAT_LOCALE,
                                },
                            )}
                        />
                        <ViewField
                            label={tr('column.due_date', 'Due Date')}
                            value={formatDateByRegionalSettings(item.due_date, {
                                locale: FORMAT_LOCALE,
                            })}
                        />
                        <ViewField
                            label={tr('column.payment_terms', 'Payment Terms')}
                            value={item.payment_terms || '-'}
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
                            label={tr(
                                'column.amount_received',
                                'Amount Received',
                            )}
                            value={formatAmount(item.amount_received)}
                        />
                        <ViewField
                            label={tr(
                                'column.credit_note_amount',
                                'Credit Note Amount',
                            )}
                            value={formatAmount(item.credit_note_amount)}
                        />
                        <ViewField
                            label={tr(
                                'column.down_payment_applied',
                                'Down Payment Applied',
                            )}
                            value={formatAmount(item.down_payment_applied)}
                        />
                        <ViewField
                            label={tr('column.amount_due', 'Amount Due')}
                            value={formatAmount(item.amount_due)}
                        />
                    </div>

                    {item.notes && (
                        <ViewField
                            label={tr('column.notes', 'Notes')}
                            value={item.notes}
                        />
                    )}

                    {item.items && item.items.length > 0 && (
                        <div className="pt-4">
                            <ViewModalItemsTable
                                items={item.items}
                                columns={itemColumns}
                                minWidthClassName="min-w-[860px]"
                                title={tr(
                                    'form_fields.customer_invoices.items_title',
                                    'Invoice Items',
                                )}
                                getRowKey={(row) => row.id}
                            />
                        </div>
                    )}

                    <DocumentAttachmentSection
                        key={item.ulid}
                        resource="customer-invoices"
                        ulid={item.ulid}
                        record={item}
                    />

                    <InvoiceReminderHistory
                        ulid={item.ulid}
                        currency={item.currency}
                    />

                    <div className="pt-4 text-sm text-muted-foreground">
                        <div>
                            {tr('column.created_by', 'Created By')}:{' '}
                            {item.created_by?.name || 'System'}
                        </div>
                        {item.sent_at && (
                            <div>
                                {t('page.customer_invoices.sent_by_on', {
                                    name: item.sent_by?.name || 'System',
                                    date: formatDateByRegionalSettings(
                                        item.sent_at,
                                        { locale: FORMAT_LOCALE },
                                    ),
                                })}
                            </div>
                        )}
                    </div>
                </div>
            </ViewModalShell>
        );
    },
);
