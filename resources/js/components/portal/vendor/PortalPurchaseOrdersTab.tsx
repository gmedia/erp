import { ViewModalShell } from '@/components/common/ViewModalShell';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Skeleton } from '@/components/ui/skeleton';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTranslation } from '@/contexts/i18n-context';
import {
    useAcknowledgePurchaseOrder,
    useVendorPurchaseOrder,
    useVendorPurchaseOrders,
} from '@/hooks/usePortalVendor';
import {
    canAcknowledgePurchaseOrder,
    extractPortalErrorMessage,
} from '@/lib/portal-vendor';
import type { PortalPurchaseOrder } from '@/types/portal';
import { formatCurrency, formatDate } from '@/utils/formatters';
import { CheckCircle2, Eye, LoaderCircle, RefreshCw } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import { PortalDetailField, PortalDetailGrid } from './PortalDetailFields';
import { PortalEmptyState } from './PortalEmptyState';
import { PortalPagination } from './PortalPagination';
import { PortalStatusBadge } from './PortalStatusBadge';

export function PortalPurchaseOrdersTab() {
    const { t } = useTranslation();
    const [page, setPage] = useState(1);
    const [selectedUlid, setSelectedUlid] = useState<string | null>(null);
    const list = useVendorPurchaseOrders(page);
    const detail = useVendorPurchaseOrder(selectedUlid);
    const acknowledge = useAcknowledgePurchaseOrder();

    const rows = list.data?.data ?? [];

    const handleAcknowledge = () => {
        if (!selectedUlid) {
            return;
        }

        acknowledge.mutate(selectedUlid, {
            onSuccess: () => toast.success(t('portal_vendor.po_acknowledged')),
            onError: (error) => toast.error(extractPortalErrorMessage(error)),
        });
    };

    return (
        <Card>
            <CardHeader className="flex flex-row items-center justify-between gap-2">
                <CardTitle>{t('portal_vendor.tab_purchase_orders')}</CardTitle>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    disabled={list.isFetching}
                    onClick={() => void list.refetch()}
                >
                    <RefreshCw
                        className={
                            list.isFetching
                                ? 'size-3.5 animate-spin'
                                : 'size-3.5'
                        }
                        aria-hidden="true"
                    />
                    {t('portal_vendor.refresh')}
                </Button>
            </CardHeader>
            <CardContent className="space-y-3">
                {list.isLoading ? (
                    <Skeleton className="h-48 w-full bg-muted" />
                ) : list.isError ? (
                    <p className="text-sm text-destructive-foreground">
                        {extractPortalErrorMessage(list.error)}
                    </p>
                ) : rows.length === 0 ? (
                    <PortalEmptyState
                        title={t('portal_vendor.empty_pos_title')}
                        description={t('portal_vendor.empty_pos_description')}
                    />
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>
                                    {t('portal_vendor.po_number')}
                                </TableHead>
                                <TableHead>
                                    {t('portal_vendor.status')}
                                </TableHead>
                                <TableHead>
                                    {t('portal_vendor.expected_delivery')}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t('portal_vendor.grand_total')}
                                </TableHead>
                                <TableHead>
                                    {t('portal_vendor.acknowledgement')}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t('common.actions')}
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {rows.map((purchaseOrder) => (
                                <TableRow key={purchaseOrder.ulid}>
                                    <TableCell>
                                        <p className="font-medium">
                                            {purchaseOrder.po_number}
                                        </p>
                                        <p className="text-xs text-muted-foreground">
                                            {formatDate(
                                                purchaseOrder.order_date,
                                            )}
                                        </p>
                                    </TableCell>
                                    <TableCell>
                                        <PortalStatusBadge
                                            status={purchaseOrder.status}
                                        />
                                    </TableCell>
                                    <TableCell>
                                        {formatDate(
                                            purchaseOrder.expected_delivery_date,
                                        )}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {formatCurrency(
                                            purchaseOrder.grand_total,
                                            {
                                                currency:
                                                    purchaseOrder.currency,
                                            },
                                        )}
                                    </TableCell>
                                    <TableCell>
                                        {purchaseOrder.supplier_acknowledged_at
                                            ? formatDate(
                                                  purchaseOrder.supplier_acknowledged_at,
                                              )
                                            : t(
                                                  'portal_vendor.not_acknowledged',
                                              )}
                                    </TableCell>
                                    <TableCell className="text-right">
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            onClick={() =>
                                                setSelectedUlid(
                                                    purchaseOrder.ulid,
                                                )
                                            }
                                        >
                                            <Eye
                                                className="size-3.5"
                                                aria-hidden="true"
                                            />
                                            {t('common.view')}
                                        </Button>
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                )}
                <PortalPagination
                    meta={list.data?.meta}
                    onPageChange={setPage}
                />
            </CardContent>

            <PurchaseOrderDetailDialog
                open={selectedUlid !== null}
                purchaseOrder={detail.data}
                isLoading={detail.isLoading}
                isError={detail.isError}
                error={detail.error}
                isAcknowledging={acknowledge.isPending}
                onClose={() => setSelectedUlid(null)}
                onRetry={() => void detail.refetch()}
                onAcknowledge={handleAcknowledge}
            />
        </Card>
    );
}

interface PurchaseOrderDetailDialogProps {
    open: boolean;
    purchaseOrder: PortalPurchaseOrder | undefined;
    isLoading: boolean;
    isError: boolean;
    error: unknown;
    isAcknowledging: boolean;
    onClose: () => void;
    onRetry: () => void;
    onAcknowledge: () => void;
}

function PurchaseOrderDetailDialog({
    open,
    purchaseOrder,
    isLoading,
    isError,
    error,
    isAcknowledging,
    onClose,
    onRetry,
    onAcknowledge,
}: Readonly<PurchaseOrderDetailDialogProps>) {
    const { t } = useTranslation();

    return (
        <ViewModalShell
            open={open}
            onClose={onClose}
            title={
                purchaseOrder?.po_number ?? t('portal_vendor.po_detail_title')
            }
            description={t('portal_vendor.po_detail_description')}
            contentClassName="sm:max-w-3xl"
            footer={
                purchaseOrder && canAcknowledgePurchaseOrder(purchaseOrder) ? (
                    <Button
                        type="button"
                        disabled={isAcknowledging}
                        onClick={onAcknowledge}
                    >
                        {isAcknowledging ? (
                            <LoaderCircle
                                className="size-3.5 animate-spin"
                                aria-hidden="true"
                            />
                        ) : (
                            <CheckCircle2
                                className="size-3.5"
                                aria-hidden="true"
                            />
                        )}
                        {t('portal_vendor.acknowledge_po')}
                    </Button>
                ) : undefined
            }
        >
            {isError ? (
                <div className="space-y-3">
                    <p className="text-sm text-destructive-foreground">
                        {extractPortalErrorMessage(error)}
                    </p>
                    <div className="flex flex-wrap gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={onRetry}
                        >
                            {t('portal_vendor.refresh')}
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={onClose}
                        >
                            {t('common.close')}
                        </Button>
                    </div>
                </div>
            ) : isLoading || !purchaseOrder ? (
                <Skeleton className="h-48 w-full bg-muted" />
            ) : (
                <div className="space-y-4">
                    <PortalDetailGrid>
                        <PortalDetailField
                            label={t('portal_vendor.status')}
                            value={
                                <PortalStatusBadge
                                    status={purchaseOrder.status}
                                />
                            }
                        />
                        <PortalDetailField
                            label={t('portal_vendor.order_date')}
                            value={formatDate(purchaseOrder.order_date)}
                        />
                        <PortalDetailField
                            label={t('portal_vendor.expected_delivery')}
                            value={formatDate(
                                purchaseOrder.expected_delivery_date,
                            )}
                        />
                        <PortalDetailField
                            label={t('portal_vendor.payment_terms')}
                            value={purchaseOrder.payment_terms ?? '-'}
                        />
                        <PortalDetailField
                            label={t('portal_vendor.grand_total')}
                            value={formatCurrency(purchaseOrder.grand_total, {
                                currency: purchaseOrder.currency,
                            })}
                        />
                        <PortalDetailField
                            label={t('portal_vendor.acknowledgement')}
                            value={
                                purchaseOrder.supplier_acknowledged_at
                                    ? formatDate(
                                          purchaseOrder.supplier_acknowledged_at,
                                      )
                                    : t('portal_vendor.not_acknowledged')
                            }
                        />
                    </PortalDetailGrid>

                    {purchaseOrder.notes ? (
                        <div className="space-y-1">
                            <p className="text-xs text-muted-foreground">
                                {t('portal_vendor.notes')}
                            </p>
                            <p className="text-sm whitespace-pre-line">
                                {purchaseOrder.notes}
                            </p>
                        </div>
                    ) : null}

                    <div className="rounded-xl bg-secondary p-2">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>
                                        {t('portal_vendor.product')}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t('portal_vendor.quantity')}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t('portal_vendor.unit_price')}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t('portal_vendor.line_total')}
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {purchaseOrder.items.map((item) => (
                                    <TableRow key={item.id}>
                                        <TableCell>
                                            <p className="font-medium">
                                                {item.product_name ?? '-'}
                                            </p>
                                            <p className="text-xs text-muted-foreground">
                                                {item.unit ?? '-'}
                                            </p>
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {item.quantity}
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {formatCurrency(item.unit_price, {
                                                currency:
                                                    purchaseOrder.currency,
                                            })}
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {formatCurrency(item.line_total, {
                                                currency:
                                                    purchaseOrder.currency,
                                            })}
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </div>
                </div>
            )}
        </ViewModalShell>
    );
}
