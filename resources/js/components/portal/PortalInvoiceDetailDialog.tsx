'use client';

import {
    formatPaymentAmount,
    PaymentIntentPanel,
} from '@/components/payments/PaymentIntentPanel';
import { PortalDialogShell } from '@/components/portal/PortalDialogShell';
import { PortalRecordTable } from '@/components/portal/PortalRecordTable';
import { PortalStatusBadge } from '@/components/portal/PortalStatusBadge';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import { useTranslation } from '@/contexts/i18n-context';
import {
    usePortalInvoiceDetail,
    usePortalTaxInvoiceDownload,
} from '@/hooks/usePortalQueries';
import { isInvoicePayable, resumablePaymentIntent } from '@/lib/portal/format';
import type {
    PortalInvoiceDetail,
    PortalInvoiceItem,
    PortalTaxInvoice,
} from '@/types/portal';
import { CreditCard, Download } from 'lucide-react';
import { useMemo } from 'react';
import { toast } from 'sonner';

interface PortalInvoiceDetailDialogProps {
    invoiceUlid: string | null;
    gatewayAvailable: boolean;
    onClose: () => void;
    onPay: (invoice: PortalInvoiceDetail) => void;
}

/** Dialog detail faktur + faktur pajak + instruksi pembayaran aktif. */
export function PortalInvoiceDetailDialog({
    invoiceUlid,
    gatewayAvailable,
    onClose,
    onPay,
}: Readonly<PortalInvoiceDetailDialogProps>) {
    const { t } = useTranslation();
    const query = usePortalInvoiceDetail(invoiceUlid);
    const download = usePortalTaxInvoiceDownload();
    const invoice = query.data ?? null;
    const activeIntent = useMemo(
        () => resumablePaymentIntent(invoice?.active_payment_intents ?? []),
        [invoice],
    );
    const money = (value: string, currency: string): string =>
        formatPaymentAmount(value, currency);

    return (
        <PortalDialogShell
            open={invoiceUlid !== null}
            onClose={onClose}
            title={t('portal_ui.invoice.title')}
            description={
                invoice ? invoice.invoice_number : t('portal_ui.loading')
            }
            testId="portal-invoice-dialog"
            footer={
                <>
                    {invoice && isInvoicePayable(invoice, gatewayAvailable) ? (
                        <Button
                            type="button"
                            data-testid="portal-invoice-pay"
                            onClick={() => onPay(invoice)}
                        >
                            <CreditCard className="mr-1.5 size-4" />
                            {t('portal_ui.invoice.pay_online')}
                        </Button>
                    ) : null}
                    <Button type="button" variant="ghost" onClick={onClose}>
                        {t('common.close')}
                    </Button>
                </>
            }
        >
            {query.isLoading ? (
                <div className="space-y-2">
                    <Skeleton className="h-24 w-full" />
                    <Skeleton className="h-32 w-full" />
                </div>
            ) : null}

            {query.isError ? (
                <p className="text-sm text-destructive-foreground">
                    {t('portal_ui.load_failed')}
                </p>
            ) : null}

            {invoice ? (
                <div className="space-y-4 text-sm">
                    <div className="grid grid-cols-2 gap-2 rounded-md border p-3">
                        <span className="text-muted-foreground">
                            {t('portal_ui.invoice.date')}
                        </span>
                        <span className="text-right">
                            {invoice.invoice_date}
                        </span>
                        <span className="text-muted-foreground">
                            {t('portal_ui.invoice.due_date')}
                        </span>
                        <span className="text-right">{invoice.due_date}</span>
                        <span className="text-muted-foreground">
                            {t('portal_ui.invoice.status')}
                        </span>
                        <span className="flex justify-end">
                            <PortalStatusBadge status={invoice.status} />
                        </span>
                        <span className="text-muted-foreground">
                            {t('portal_ui.invoice.subtotal')}
                        </span>
                        <span className="text-right tabular-nums">
                            {money(invoice.subtotal, invoice.currency)}
                        </span>
                        <span className="text-muted-foreground">
                            {t('portal_ui.invoice.tax')}
                        </span>
                        <span className="text-right tabular-nums">
                            {money(invoice.tax_amount, invoice.currency)}
                        </span>
                        <span className="text-muted-foreground">
                            {t('portal_ui.invoice.discount')}
                        </span>
                        <span className="text-right tabular-nums">
                            {money(invoice.discount_amount, invoice.currency)}
                        </span>
                        <span className="font-medium">
                            {t('portal_ui.invoice.total')}
                        </span>
                        <span className="text-right font-medium tabular-nums">
                            {money(invoice.grand_total, invoice.currency)}
                        </span>
                        <span className="text-muted-foreground">
                            {t('portal_ui.invoice.paid')}
                        </span>
                        <span className="text-right tabular-nums">
                            {money(invoice.amount_received, invoice.currency)}
                        </span>
                        <span className="text-muted-foreground">
                            {t('portal_ui.invoice.credit_note')}
                        </span>
                        <span className="text-right tabular-nums">
                            {money(
                                invoice.credit_note_amount,
                                invoice.currency,
                            )}
                        </span>
                        <span className="text-muted-foreground">
                            {t('portal_ui.invoice.down_payment_applied')}
                        </span>
                        <span className="text-right tabular-nums">
                            {money(
                                invoice.down_payment_applied,
                                invoice.currency,
                            )}
                        </span>
                        <span className="font-medium">
                            {t('portal_ui.invoice.outstanding')}
                        </span>
                        <span className="text-right font-semibold text-success tabular-nums">
                            {money(
                                invoice.outstanding_amount,
                                invoice.currency,
                            )}
                        </span>
                    </div>

                    <section className="space-y-2">
                        <h3 className="text-sm font-semibold">
                            {t('portal_ui.invoice.items')}
                        </h3>
                        <PortalRecordTable<PortalInvoiceItem>
                            rows={invoice.items}
                            columns={[
                                {
                                    key: 'description',
                                    header: t(
                                        'portal_ui.invoice.item_description',
                                    ),
                                    cell: (item) =>
                                        item.product_name ??
                                        item.description ??
                                        '-',
                                },
                                {
                                    key: 'qty',
                                    header: t('portal_ui.invoice.item_qty'),
                                    className: 'text-right tabular-nums',
                                    cell: (item) => item.quantity,
                                },
                                {
                                    key: 'price',
                                    header: t('portal_ui.invoice.item_price'),
                                    className: 'text-right tabular-nums',
                                    cell: (item) =>
                                        money(
                                            item.unit_price,
                                            invoice.currency,
                                        ),
                                },
                                {
                                    key: 'total',
                                    header: t('portal_ui.invoice.item_total'),
                                    className: 'text-right tabular-nums',
                                    cell: (item) =>
                                        money(
                                            item.line_total,
                                            invoice.currency,
                                        ),
                                },
                            ]}
                            getRowKey={(item) => String(item.id)}
                            emptyLabel={t('portal_ui.invoice.no_items')}
                            testId="portal-invoice-items"
                        />
                    </section>

                    {invoice.tax_invoices.length > 0 ? (
                        <section className="space-y-2">
                            <div className="flex items-center justify-between gap-2">
                                <h3 className="text-sm font-semibold">
                                    {t('portal_ui.invoice.tax_invoices')}
                                </h3>
                                <Button
                                    type="button"
                                    variant="secondary"
                                    size="sm"
                                    disabled={download.isPending}
                                    data-testid="portal-tax-invoice-download"
                                    onClick={() =>
                                        download.mutate(
                                            {
                                                invoiceUlid: invoice.ulid,
                                                invoiceNumber:
                                                    invoice.invoice_number,
                                            },
                                            {
                                                onError: () =>
                                                    toast.error(
                                                        t(
                                                            'portal_ui.invoice.download_tax_invoice_failed',
                                                        ),
                                                    ),
                                            },
                                        )
                                    }
                                >
                                    <Download className="mr-1.5 size-4" />
                                    {t(
                                        'portal_ui.invoice.download_tax_invoice',
                                    )}
                                </Button>
                            </div>
                            <PortalRecordTable<PortalTaxInvoice>
                                rows={invoice.tax_invoices}
                                columns={[
                                    {
                                        key: 'number',
                                        header: t(
                                            'portal_ui.invoice.tax_invoice_number',
                                        ),
                                        cell: (tax) =>
                                            tax.tax_invoice_number ?? '-',
                                    },
                                    {
                                        key: 'date',
                                        header: t('portal_ui.invoice.tax_date'),
                                        cell: (tax) => tax.tax_date,
                                    },
                                    {
                                        key: 'dpp',
                                        header: t('portal_ui.invoice.dpp'),
                                        className: 'text-right tabular-nums',
                                        cell: (tax) =>
                                            money(tax.dpp_idr, 'IDR'),
                                    },
                                    {
                                        key: 'ppn',
                                        header: t('portal_ui.invoice.ppn'),
                                        className: 'text-right tabular-nums',
                                        cell: (tax) =>
                                            money(tax.ppn_idr, 'IDR'),
                                    },
                                ]}
                                getRowKey={(tax) => tax.ulid}
                                testId="portal-invoice-tax-invoices"
                            />
                        </section>
                    ) : null}

                    {activeIntent ? (
                        <section className="space-y-2">
                            <h3 className="text-sm font-semibold">
                                {t('portal_ui.pay.active_instruction')}
                            </h3>
                            <PaymentIntentPanel
                                intent={activeIntent}
                                translationPrefix="portal_ui.pay"
                                statusKeyPrefix="portal_ui"
                                testId="portal-invoice-active-intent"
                            />
                        </section>
                    ) : null}

                    {invoice.notes ? (
                        <section className="space-y-1">
                            <h3 className="text-sm font-semibold">
                                {t('portal_ui.invoice.notes')}
                            </h3>
                            <p className="text-muted-foreground">
                                {invoice.notes}
                            </p>
                        </section>
                    ) : null}
                </div>
            ) : null}
        </PortalDialogShell>
    );
}
