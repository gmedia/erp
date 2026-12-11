'use client';

import { formatPaymentAmount } from '@/components/payments/PaymentIntentPanel';
import { PortalDialogShell } from '@/components/portal/PortalDialogShell';
import { PortalRecordTable } from '@/components/portal/PortalRecordTable';
import { PortalStatusBadge } from '@/components/portal/PortalStatusBadge';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import { useTranslation } from '@/contexts/i18n-context';
import { usePortalOrderDetail } from '@/hooks/usePortalQueries';
import { deliveryTimeline } from '@/lib/portal/format';
import { cn } from '@/lib/utils';
import type { PortalOrderItem } from '@/types/portal';

interface PortalOrderDetailDialogProps {
    orderUlid: string | null;
    onClose: () => void;
}

/** Dialog detail pesanan + surat jalan + linimasa pemenuhan. */
export function PortalOrderDetailDialog({
    orderUlid,
    onClose,
}: Readonly<PortalOrderDetailDialogProps>) {
    const { t } = useTranslation();
    const query = usePortalOrderDetail(orderUlid);
    const order = query.data ?? null;
    const money = (value: string, currency: string): string =>
        formatPaymentAmount(value, currency);

    return (
        <PortalDialogShell
            open={orderUlid !== null}
            onClose={onClose}
            title={t('portal_ui.order.title')}
            description={order ? order.order_number : t('portal_ui.loading')}
            testId="portal-order-dialog"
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

            {order ? (
                <div className="space-y-4 text-sm">
                    <div className="grid grid-cols-2 gap-2 rounded-md border p-3">
                        <span className="text-muted-foreground">
                            {t('portal_ui.order.date')}
                        </span>
                        <span className="text-right">{order.order_date}</span>
                        <span className="text-muted-foreground">
                            {t('portal_ui.order.expected_delivery')}
                        </span>
                        <span className="text-right">
                            {order.expected_delivery_date ?? '-'}
                        </span>
                        <span className="text-muted-foreground">
                            {t('portal_ui.order.status')}
                        </span>
                        <span className="flex justify-end">
                            <PortalStatusBadge status={order.status} />
                        </span>
                        <span className="text-muted-foreground">
                            {t('portal_ui.order.total')}
                        </span>
                        <span className="text-right tabular-nums">
                            {money(order.grand_total, order.currency)}
                        </span>
                        <span className="text-muted-foreground">
                            {t('portal_ui.order.billed')}
                        </span>
                        <span className="text-right tabular-nums">
                            {money(order.billed_amount, order.currency)}
                        </span>
                        <span className="text-muted-foreground">
                            {t('portal_ui.order.unbilled')}
                        </span>
                        <span className="text-right tabular-nums">
                            {money(order.unbilled_amount, order.currency)}
                        </span>
                    </div>

                    <section className="space-y-2">
                        <h3 className="text-sm font-semibold">
                            {t('portal_ui.order.items')}
                        </h3>
                        <PortalRecordTable<PortalOrderItem>
                            rows={order.items}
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
                                    key: 'delivered',
                                    header: t('portal_ui.order.item_delivered'),
                                    className: 'text-right tabular-nums',
                                    cell: (item) => item.delivered_quantity,
                                },
                                {
                                    key: 'total',
                                    header: t('portal_ui.invoice.item_total'),
                                    className: 'text-right tabular-nums',
                                    cell: (item) =>
                                        money(item.line_total, order.currency),
                                },
                            ]}
                            getRowKey={(item) => String(item.id)}
                            emptyLabel={t('portal_ui.invoice.no_items')}
                            testId="portal-order-items"
                        />
                    </section>

                    <section className="space-y-2">
                        <h3 className="text-sm font-semibold">
                            {t('portal_ui.order.deliveries')}
                        </h3>
                        {order.deliveries.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                {t('portal_ui.order.no_deliveries')}
                            </p>
                        ) : (
                            <div className="space-y-3">
                                {order.deliveries.map((delivery) => (
                                    <div
                                        key={delivery.ulid}
                                        className="space-y-3 rounded-xl bg-card p-3"
                                        data-testid={`portal-delivery-${delivery.ulid}`}
                                    >
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <div>
                                                <p className="font-medium">
                                                    {delivery.delivery_number}
                                                </p>
                                                <p className="text-xs text-muted-foreground">
                                                    {t(
                                                        'portal_ui.order.delivery_date',
                                                    )}
                                                    : {delivery.delivery_date}
                                                    {delivery.tracking_number
                                                        ? ` · ${t('portal_ui.order.tracking')}: ${delivery.tracking_number}`
                                                        : ''}
                                                </p>
                                            </div>
                                            <PortalStatusBadge
                                                status={delivery.status}
                                            />
                                        </div>

                                        <ol className="grid grid-cols-3 gap-2">
                                            {deliveryTimeline(delivery).map(
                                                (step, index) => (
                                                    <li
                                                        key={step.step}
                                                        className="space-y-1"
                                                    >
                                                        <div className="flex items-center gap-2">
                                                            <span
                                                                className={cn(
                                                                    'size-2.5 rounded-full',
                                                                    step.done
                                                                        ? 'bg-primary'
                                                                        : 'bg-muted',
                                                                )}
                                                            />
                                                            <span
                                                                className={cn(
                                                                    'text-xs font-medium',
                                                                    step.done
                                                                        ? 'text-foreground'
                                                                        : 'text-muted-foreground',
                                                                )}
                                                            >
                                                                {t(
                                                                    `portal_ui.order.timeline_${step.step}`,
                                                                )}
                                                            </span>
                                                        </div>
                                                        <p className="pl-5 text-xs text-muted-foreground">
                                                            {step.at ?? '-'}
                                                        </p>
                                                        {index < 2 ? (
                                                            <span className="sr-only">
                                                                {t(
                                                                    'portal_ui.order.timeline',
                                                                )}
                                                            </span>
                                                        ) : null}
                                                    </li>
                                                ),
                                            )}
                                        </ol>
                                    </div>
                                ))}
                            </div>
                        )}
                    </section>

                    {order.notes ? (
                        <section className="space-y-1">
                            <h3 className="text-sm font-semibold">
                                {t('portal_ui.invoice.notes')}
                            </h3>
                            <p className="text-muted-foreground">
                                {order.notes}
                            </p>
                        </section>
                    ) : null}
                </div>
            ) : null}
        </PortalDialogShell>
    );
}
