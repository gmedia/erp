'use client';

import { memo } from 'react';

import { StatusText } from '@/components/common/StatusBadgeLabel';
import { TranslatedText } from '@/components/common/TranslatedText';
import { ViewField } from '@/components/common/ViewField';
import { ViewModalShell } from '@/components/common/ViewModalShell';
import {
    canCancelTaxInvoice,
    canCreateNotaRetur,
    canDeleteTaxInvoice,
    canMarkTaxInvoiceReady,
    canReplaceTaxInvoice,
} from '@/components/tax/taxInvoiceStatusRules';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import { type TaxInvoice } from '@/types/tax';
import { formatCurrency } from '@/utils/formatters';

export interface TaxInvoiceDetailActions {
    canCreate: boolean;
    canEdit: boolean;
    canDelete: boolean;
    onEdit: (invoice: TaxInvoice) => void;
    onDelete: (invoice: TaxInvoice) => void;
    onReady: (invoice: TaxInvoice) => void;
    onReplace: (invoice: TaxInvoice) => void;
    onNotaRetur: (invoice: TaxInvoice) => void;
    onCancel: (invoice: TaxInvoice) => void;
}

interface TaxInvoiceDetailDialogProps {
    open: boolean;
    onClose: () => void;
    invoice: TaxInvoice | null;
    actions: TaxInvoiceDetailActions;
}

function TaxInvoiceDetailFooter({
    invoice,
    actions,
}: Readonly<{ invoice: TaxInvoice; actions: TaxInvoiceDetailActions }>) {
    const isDraft = invoice.status === 'draft';

    return (
        <div className="flex flex-wrap justify-end gap-2">
            {actions.canEdit && isDraft && (
                <Button
                    type="button"
                    variant="outline"
                    onClick={() => actions.onEdit(invoice)}
                >
                    <TranslatedText k="common.edit" fallback="Edit" />
                </Button>
            )}
            {actions.canDelete && canDeleteTaxInvoice(invoice) && (
                <Button
                    type="button"
                    variant="destructive-soft"
                    onClick={() => actions.onDelete(invoice)}
                >
                    <TranslatedText k="common.delete" fallback="Delete" />
                </Button>
            )}
            {actions.canEdit && canMarkTaxInvoiceReady(invoice) && (
                <Button type="button" onClick={() => actions.onReady(invoice)}>
                    <TranslatedText
                        k="tax_invoices.action_ready"
                        fallback="Mark ready"
                    />
                </Button>
            )}
            {actions.canCreate && canReplaceTaxInvoice(invoice) && (
                <Button
                    type="button"
                    variant="outline"
                    onClick={() => actions.onReplace(invoice)}
                >
                    <TranslatedText
                        k="tax_invoices.action_replace"
                        fallback="Replacement invoice"
                    />
                </Button>
            )}
            {actions.canCreate && canCreateNotaRetur(invoice) && (
                <Button
                    type="button"
                    variant="outline"
                    onClick={() => actions.onNotaRetur(invoice)}
                >
                    <TranslatedText
                        k="tax_invoices.action_nota_retur"
                        fallback="Credit note (nota retur)"
                    />
                </Button>
            )}
            {actions.canEdit && canCancelTaxInvoice(invoice) && (
                <Button
                    type="button"
                    variant="outline"
                    onClick={() => actions.onCancel(invoice)}
                >
                    <TranslatedText
                        k="tax_invoices.action_cancel"
                        fallback="Cancel"
                    />
                </Button>
            )}
        </div>
    );
}

export const TaxInvoiceDetailDialog = memo<TaxInvoiceDetailDialogProps>(
    function TaxInvoiceDetailDialog({ open, onClose, invoice, actions }) {
        const { t } = useTranslation();

        if (!invoice) {
            return null;
        }

        return (
            <ViewModalShell
                open={open}
                onClose={onClose}
                title={invoice.tax_invoice_number}
                description={t('common.view_details')}
                footer={
                    <TaxInvoiceDetailFooter
                        invoice={invoice}
                        actions={actions}
                    />
                }
            >
                <div className="grid gap-3 py-2 sm:grid-cols-2">
                    <ViewField
                        label={t('column.status')}
                        value={<StatusText status={invoice.status} />}
                    />
                    <ViewField
                        label={t('column.tax_date')}
                        value={invoice.tax_date}
                    />
                    <ViewField
                        label={t('column.counterparty')}
                        value={invoice.counterparty_name}
                    />
                    <ViewField
                        label={t('column.document_kind')}
                        value={t(`tax_invoices.kind_${invoice.document_kind}`)}
                    />
                    <ViewField
                        label={t('tax_invoices.dpp')}
                        value={formatCurrency(invoice.dpp_idr)}
                    />
                    <ViewField
                        label={t('tax_invoices.ppn')}
                        value={formatCurrency(invoice.ppn_idr)}
                    />
                    <ViewField
                        label={t('tax_invoices.ppnbm')}
                        value={formatCurrency(invoice.ppnbm_idr)}
                    />
                    <ViewField
                        label={t('tax_invoices.npwp')}
                        value={invoice.counterparty_npwp_16}
                    />
                </div>
            </ViewModalShell>
        );
    },
);
