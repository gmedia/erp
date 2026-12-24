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
import { useTranslation } from '@/contexts/i18n-context';
import {
    type SalesQuotation,
    type SalesQuotationItem,
} from '@/types/sales-quotation';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import { FORMAT_LOCALE } from '@/utils/formatters';
import React from 'react';

interface SalesQuotationViewModalProps {
    open: boolean;
    onClose: () => void;
    item: SalesQuotation | null;
}

function createSalesQuotationItemColumns(
    formatAmount: ReturnType<typeof createAmountFormatter>,
    translate: LabelTranslator,
): ViewModalItemsTableColumn<SalesQuotationItem>[] {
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
        ...createPricingColumns<SalesQuotationItem>(formatAmount, translate),
    ];
}

export const SalesQuotationViewModal = React.memo(
    ({ item, open, onClose }: SalesQuotationViewModalProps) => {
        const { t } = useTranslation();
        const tr = (key: string, fallback: string) => {
            const translated = t(key);
            return translated === key ? fallback : translated;
        };

        if (!item) return null;

        const formatAmount = createAmountFormatter(item.currency);
        const itemColumns = createSalesQuotationItemColumns(formatAmount, tr);

        return (
            <ViewModalShell
                open={open}
                onClose={onClose}
                title={tr(
                    'page.sales_quotations.view_title',
                    'Sales Quotation Details',
                )}
                description={tr(
                    'page.sales_quotations.view_description',
                    'View quotation details and items',
                )}
                contentClassName="sm:max-w-7xl"
                footerClassName="sm:flex-wrap sm:items-center"
                footer={
                    <>
                        <SendDocumentEmail
                            resource="sales-quotations"
                            ulid={item.ulid}
                            documentNumber={item.quotation_number}
                            partyEmail={item.customer?.email}
                        />
                        <DocumentPdfActions
                            resource="sales-quotations"
                            ulid={item.ulid}
                            documentNumber={item.quotation_number}
                        />
                    </>
                }
            >
                <div className="space-y-4 py-4">
                    <div className="grid grid-cols-2 gap-4">
                        <ViewField
                            label={tr(
                                'column.quotation_number',
                                'Quotation Number',
                            )}
                            value={item.quotation_number || '-'}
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
                            label={tr(
                                'column.quotation_date',
                                'Quotation Date',
                            )}
                            value={formatDateByRegionalSettings(
                                item.quotation_date,
                                { locale: FORMAT_LOCALE },
                            )}
                        />
                        <ViewField
                            label={tr('column.valid_until', 'Valid Until')}
                            value={
                                item.valid_until
                                    ? formatDateByRegionalSettings(
                                          item.valid_until,
                                          { locale: FORMAT_LOCALE },
                                      )
                                    : '-'
                            }
                        />
                        <ViewField
                            label={tr('column.status', 'Status')}
                            value={<StatusBadgeLabel status={item.status} />}
                        />
                        <ViewField
                            label={tr('column.grand_total', 'Grand Total')}
                            value={formatAmount(item.grand_total)}
                        />
                    </div>

                    <ViewModalItemsTable
                        items={item.items ?? []}
                        columns={itemColumns}
                        minWidthClassName="min-w-[860px]"
                        title={tr(
                            'form_fields.sales_quotations.items_title',
                            'Quotation Items',
                        )}
                    />
                </div>
            </ViewModalShell>
        );
    },
);

SalesQuotationViewModal.displayName = 'SalesQuotationViewModal';
