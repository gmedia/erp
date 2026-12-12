'use client';

import { formatPaymentAmount } from '@/components/payments/PaymentIntentPanel';
import { PortalDialogShell } from '@/components/portal/PortalDialogShell';
import { PortalRecordTable } from '@/components/portal/PortalRecordTable';
import { PortalStatusBadge } from '@/components/portal/PortalStatusBadge';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import { useTranslation } from '@/contexts/i18n-context';
import { usePortalReceiptDetail } from '@/hooks/usePortalQueries';
import type { PortalReceiptAllocation } from '@/types/portal';

interface PortalReceiptDetailDialogProps {
    receiptUlid: string | null;
    onClose: () => void;
}

/** Dialog detail penerimaan pembayaran + alokasi ke faktur. */
export function PortalReceiptDetailDialog({
    receiptUlid,
    onClose,
}: Readonly<PortalReceiptDetailDialogProps>) {
    const { t } = useTranslation();
    const query = usePortalReceiptDetail(receiptUlid);
    const receipt = query.data ?? null;
    const money = (value: string, currency: string): string =>
        formatPaymentAmount(value, currency);

    return (
        <PortalDialogShell
            open={receiptUlid !== null}
            onClose={onClose}
            title={t('portal_ui.receipt.title')}
            description={
                receipt ? receipt.receipt_number : t('portal_ui.loading')
            }
            testId="portal-receipt-dialog"
            footer={
                <Button type="button" variant="ghost" onClick={onClose}>
                    {t('common.close')}
                </Button>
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

            {receipt ? (
                <div className="space-y-4 text-sm">
                    <div className="grid grid-cols-2 gap-2 rounded-md border p-3">
                        <span className="text-muted-foreground">
                            {t('portal_ui.receipt.date')}
                        </span>
                        <span className="text-right">
                            {receipt.receipt_date}
                        </span>
                        <span className="text-muted-foreground">
                            {t('portal_ui.receipt.method')}
                        </span>
                        <span className="text-right">
                            {receipt.payment_method}
                        </span>
                        <span className="text-muted-foreground">
                            {t('portal_ui.receipt.status')}
                        </span>
                        <span className="flex justify-end">
                            <PortalStatusBadge status={receipt.status} />
                        </span>
                        <span className="text-muted-foreground">
                            {t('portal_ui.receipt.reference')}
                        </span>
                        <span className="text-right">
                            {receipt.reference ?? '-'}
                        </span>
                        <span className="font-medium">
                            {t('portal_ui.receipt.total')}
                        </span>
                        <span className="text-right font-medium tabular-nums">
                            {money(receipt.total_amount, receipt.currency)}
                        </span>
                        <span className="text-muted-foreground">
                            {t('portal_ui.receipt.allocated')}
                        </span>
                        <span className="text-right tabular-nums">
                            {money(receipt.total_allocated, receipt.currency)}
                        </span>
                        <span className="text-muted-foreground">
                            {t('portal_ui.receipt.unallocated')}
                        </span>
                        <span className="text-right tabular-nums">
                            {money(receipt.total_unallocated, receipt.currency)}
                        </span>
                    </div>

                    <section className="space-y-2">
                        <h3 className="text-sm font-semibold">
                            {t('portal_ui.receipt.allocations')}
                        </h3>
                        <PortalRecordTable<PortalReceiptAllocation>
                            rows={receipt.allocations}
                            columns={[
                                {
                                    key: 'invoice',
                                    header: t('portal_ui.receipt.invoice'),
                                    cell: (allocation) =>
                                        allocation.customer_invoice_number,
                                },
                                {
                                    key: 'amount',
                                    header: t(
                                        'portal_ui.receipt.allocated_amount',
                                    ),
                                    className: 'text-right tabular-nums',
                                    cell: (allocation) =>
                                        money(
                                            allocation.allocated_amount,
                                            receipt.currency,
                                        ),
                                },
                            ]}
                            getRowKey={(allocation) => String(allocation.id)}
                            emptyLabel={t('portal_ui.receipt.no_allocations')}
                            testId="portal-receipt-allocations"
                        />
                    </section>

                    {receipt.notes ? (
                        <section className="space-y-1">
                            <h3 className="text-sm font-semibold">
                                {t('portal_ui.invoice.notes')}
                            </h3>
                            <p className="text-muted-foreground">
                                {receipt.notes}
                            </p>
                        </section>
                    ) : null}
                </div>
            ) : null}
        </PortalDialogShell>
    );
}
