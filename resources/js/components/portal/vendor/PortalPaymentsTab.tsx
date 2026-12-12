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
import { useVendorPayment, useVendorPayments } from '@/hooks/usePortalVendor';
import { extractPortalErrorMessage } from '@/lib/portal-vendor';
import { formatStatusLabel } from '@/lib/status-badge';
import type { PortalPayment } from '@/types/portal';
import { formatCurrency, formatDate } from '@/utils/formatters';
import { Eye } from 'lucide-react';
import { useState } from 'react';
import { PortalDetailField, PortalDetailGrid } from './PortalDetailFields';
import { PortalEmptyState } from './PortalEmptyState';
import { PortalPagination } from './PortalPagination';
import { PortalStatusBadge } from './PortalStatusBadge';

export function PortalPaymentsTab() {
    const { t } = useTranslation();
    const [page, setPage] = useState(1);
    const [selectedUlid, setSelectedUlid] = useState<string | null>(null);
    const list = useVendorPayments(page);
    const detail = useVendorPayment(selectedUlid);

    const rows = list.data?.data ?? [];

    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('portal_vendor.tab_payments')}</CardTitle>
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
                        title={t('portal_vendor.empty_payments_title')}
                        description={t(
                            'portal_vendor.empty_payments_description',
                        )}
                    />
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>
                                    {t('portal_vendor.payment_number')}
                                </TableHead>
                                <TableHead>
                                    {t('portal_vendor.payment_date')}
                                </TableHead>
                                <TableHead>
                                    {t('portal_vendor.payment_method')}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t('portal_vendor.total_amount')}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t('portal_vendor.total_allocated')}
                                </TableHead>
                                <TableHead>
                                    {t('portal_vendor.status')}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t('common.actions')}
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {rows.map((payment) => (
                                <TableRow key={payment.ulid}>
                                    <TableCell>
                                        <p className="font-medium">
                                            {payment.payment_number}
                                        </p>
                                        <p className="text-xs text-muted-foreground">
                                            {payment.reference ?? '-'}
                                        </p>
                                    </TableCell>
                                    <TableCell>
                                        {formatDate(payment.payment_date)}
                                    </TableCell>
                                    <TableCell>
                                        {formatStatusLabel(
                                            payment.payment_method,
                                        )}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {formatCurrency(payment.total_amount, {
                                            currency: payment.currency,
                                        })}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {formatCurrency(
                                            payment.total_allocated,
                                            { currency: payment.currency },
                                        )}
                                    </TableCell>
                                    <TableCell>
                                        <PortalStatusBadge
                                            status={payment.status}
                                        />
                                    </TableCell>
                                    <TableCell className="text-right">
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            onClick={() =>
                                                setSelectedUlid(payment.ulid)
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

            <PaymentDetailDialog
                open={selectedUlid !== null}
                payment={detail.data}
                isLoading={detail.isLoading}
                isError={detail.isError}
                error={detail.error}
                onClose={() => setSelectedUlid(null)}
                onRetry={() => void detail.refetch()}
            />
        </Card>
    );
}

interface PaymentDetailDialogProps {
    open: boolean;
    payment: PortalPayment | undefined;
    isLoading: boolean;
    isError: boolean;
    error: unknown;
    onClose: () => void;
    onRetry: () => void;
}

function PaymentDetailDialog({
    open,
    payment,
    isLoading,
    isError,
    error,
    onClose,
    onRetry,
}: Readonly<PaymentDetailDialogProps>) {
    const { t } = useTranslation();

    return (
        <ViewModalShell
            open={open}
            onClose={onClose}
            title={
                payment?.payment_number ??
                t('portal_vendor.payment_detail_title')
            }
            description={t('portal_vendor.payment_detail_description')}
            contentClassName="sm:max-w-3xl"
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
            ) : isLoading || !payment ? (
                <Skeleton className="h-48 w-full bg-muted" />
            ) : (
                <div className="space-y-4">
                    <PortalDetailGrid>
                        <PortalDetailField
                            label={t('portal_vendor.status')}
                            value={
                                <PortalStatusBadge status={payment.status} />
                            }
                        />
                        <PortalDetailField
                            label={t('portal_vendor.payment_date')}
                            value={formatDate(payment.payment_date)}
                        />
                        <PortalDetailField
                            label={t('portal_vendor.payment_method')}
                            value={formatStatusLabel(payment.payment_method)}
                        />
                        <PortalDetailField
                            label={t('portal_vendor.reference')}
                            value={payment.reference ?? '-'}
                        />
                        <PortalDetailField
                            label={t('portal_vendor.total_amount')}
                            value={formatCurrency(payment.total_amount, {
                                currency: payment.currency,
                            })}
                        />
                        <PortalDetailField
                            label={t('portal_vendor.total_allocated')}
                            value={formatCurrency(payment.total_allocated, {
                                currency: payment.currency,
                            })}
                        />
                        <PortalDetailField
                            label={t('portal_vendor.total_unallocated')}
                            value={formatCurrency(payment.total_unallocated, {
                                currency: payment.currency,
                            })}
                        />
                    </PortalDetailGrid>

                    {payment.notes ? (
                        <div className="space-y-1">
                            <p className="text-xs text-muted-foreground">
                                {t('portal_vendor.notes')}
                            </p>
                            <p className="text-sm whitespace-pre-line">
                                {payment.notes}
                            </p>
                        </div>
                    ) : null}

                    <div className="space-y-2">
                        <p className="text-sm font-semibold">
                            {t('portal_vendor.allocations')}
                        </p>
                        {payment.allocations.length === 0 ? (
                            <p className="text-xs text-muted-foreground">
                                {t('portal_vendor.no_allocations')}
                            </p>
                        ) : (
                            <div className="rounded-xl bg-secondary p-2">
                                <Table>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead>
                                                {t('portal_vendor.bill_number')}
                                            </TableHead>
                                            <TableHead className="text-right">
                                                {t(
                                                    'portal_vendor.allocated_amount',
                                                )}
                                            </TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {payment.allocations.map(
                                            (allocation) => (
                                                <TableRow
                                                    key={allocation.bill_ulid}
                                                >
                                                    <TableCell>
                                                        {allocation.bill_number}
                                                    </TableCell>
                                                    <TableCell className="text-right tabular-nums">
                                                        {formatCurrency(
                                                            allocation.allocated_amount,
                                                            {
                                                                currency:
                                                                    payment.currency,
                                                            },
                                                        )}
                                                    </TableCell>
                                                </TableRow>
                                            ),
                                        )}
                                    </TableBody>
                                </Table>
                            </div>
                        )}
                    </div>
                </div>
            )}
        </ViewModalShell>
    );
}
