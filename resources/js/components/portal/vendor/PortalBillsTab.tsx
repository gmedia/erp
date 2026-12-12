import { ViewModalShell } from '@/components/common/ViewModalShell';
import { Badge } from '@/components/ui/badge';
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
import { useVendorBill, useVendorBills } from '@/hooks/usePortalVendor';
import { extractPortalErrorMessage } from '@/lib/portal-vendor';
import type { PortalBill } from '@/types/portal';
import { formatCurrency, formatDate } from '@/utils/formatters';
import { Eye, Plus } from 'lucide-react';
import { useState } from 'react';
import { PortalDetailField, PortalDetailGrid } from './PortalDetailFields';
import { PortalEmptyState } from './PortalEmptyState';
import { PortalPagination } from './PortalPagination';
import { PortalStatusBadge } from './PortalStatusBadge';
import { PortalSubmitBillDialog } from './PortalSubmitBillDialog';

export function PortalBillsTab() {
    const { t } = useTranslation();
    const [page, setPage] = useState(1);
    const [selectedUlid, setSelectedUlid] = useState<string | null>(null);
    const [submitOpen, setSubmitOpen] = useState(false);
    const list = useVendorBills(page);
    const detail = useVendorBill(selectedUlid);

    const rows = list.data?.data ?? [];

    return (
        <Card>
            <CardHeader className="flex flex-row flex-wrap items-center justify-between gap-2">
                <CardTitle>{t('portal_vendor.tab_bills')}</CardTitle>
                <Button
                    type="button"
                    size="sm"
                    onClick={() => setSubmitOpen(true)}
                >
                    <Plus className="size-3.5" aria-hidden="true" />
                    {t('portal_vendor.submit_bill')}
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
                        title={t('portal_vendor.empty_bills_title')}
                        description={t('portal_vendor.empty_bills_description')}
                    />
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>
                                    {t('portal_vendor.bill_number')}
                                </TableHead>
                                <TableHead>
                                    {t('portal_vendor.purchase_order')}
                                </TableHead>
                                <TableHead>
                                    {t('portal_vendor.bill_date')}
                                </TableHead>
                                <TableHead>
                                    {t('portal_vendor.due_date')}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t('portal_vendor.grand_total')}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t('portal_vendor.amount_due')}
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
                            {rows.map((bill) => (
                                <TableRow key={bill.ulid}>
                                    <TableCell>
                                        <p className="font-medium">
                                            {bill.bill_number}
                                        </p>
                                        <p className="text-xs text-muted-foreground">
                                            {bill.supplier_invoice_number}
                                        </p>
                                    </TableCell>
                                    <TableCell>
                                        {bill.purchase_order?.po_number ?? '-'}
                                    </TableCell>
                                    <TableCell>
                                        {formatDate(bill.bill_date)}
                                    </TableCell>
                                    <TableCell>
                                        {formatDate(bill.due_date)}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {formatCurrency(bill.grand_total, {
                                            currency: bill.currency,
                                        })}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {formatCurrency(bill.amount_due, {
                                            currency: bill.currency,
                                        })}
                                    </TableCell>
                                    <TableCell>
                                        <PortalStatusBadge
                                            status={bill.status}
                                        />
                                    </TableCell>
                                    <TableCell className="text-right">
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            onClick={() =>
                                                setSelectedUlid(bill.ulid)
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

            <BillDetailDialog
                open={selectedUlid !== null}
                bill={detail.data}
                isLoading={detail.isLoading}
                isError={detail.isError}
                error={detail.error}
                onClose={() => setSelectedUlid(null)}
                onRetry={() => void detail.refetch()}
            />

            <PortalSubmitBillDialog
                open={submitOpen}
                onClose={() => setSubmitOpen(false)}
            />
        </Card>
    );
}

interface BillDetailDialogProps {
    open: boolean;
    bill: PortalBill | undefined;
    isLoading: boolean;
    isError: boolean;
    error: unknown;
    onClose: () => void;
    onRetry: () => void;
}

function BillDetailDialog({
    open,
    bill,
    isLoading,
    isError,
    error,
    onClose,
    onRetry,
}: Readonly<BillDetailDialogProps>) {
    const { t } = useTranslation();

    return (
        <ViewModalShell
            open={open}
            onClose={onClose}
            title={bill?.bill_number ?? t('portal_vendor.bill_detail_title')}
            description={t('portal_vendor.bill_detail_description')}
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
            ) : isLoading || !bill ? (
                <Skeleton className="h-48 w-full bg-muted" />
            ) : (
                <div className="space-y-4">
                    <PortalDetailGrid>
                        <PortalDetailField
                            label={t('portal_vendor.status')}
                            value={<PortalStatusBadge status={bill.status} />}
                        />
                        <PortalDetailField
                            label={t('portal_vendor.purchase_order')}
                            value={bill.purchase_order?.po_number ?? '-'}
                        />
                        <PortalDetailField
                            label={t('portal_vendor.supplier_invoice_number')}
                            value={bill.supplier_invoice_number}
                        />
                        <PortalDetailField
                            label={t('portal_vendor.supplier_invoice_date')}
                            value={formatDate(bill.supplier_invoice_date)}
                        />
                        <PortalDetailField
                            label={t('portal_vendor.bill_date')}
                            value={formatDate(bill.bill_date)}
                        />
                        <PortalDetailField
                            label={t('portal_vendor.due_date')}
                            value={formatDate(bill.due_date)}
                        />
                        <PortalDetailField
                            label={t('portal_vendor.grand_total')}
                            value={formatCurrency(bill.grand_total, {
                                currency: bill.currency,
                            })}
                        />
                        <PortalDetailField
                            label={t('portal_vendor.amount_due')}
                            value={formatCurrency(bill.amount_due, {
                                currency: bill.currency,
                            })}
                        />
                    </PortalDetailGrid>

                    <div className="flex flex-wrap items-center gap-2">
                        <Badge variant="outline">
                            {bill.submitted_via_portal
                                ? t('portal_vendor.submitted_via_portal')
                                : t('portal_vendor.submitted_internal')}
                        </Badge>
                        {bill.attachment_original_name ? (
                            <Badge variant="neutral">
                                {bill.attachment_original_name}
                            </Badge>
                        ) : null}
                    </div>

                    {bill.notes ? (
                        <div className="space-y-1">
                            <p className="text-xs text-muted-foreground">
                                {t('portal_vendor.notes')}
                            </p>
                            <p className="text-sm whitespace-pre-line">
                                {bill.notes}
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
                                {bill.items.map((item) => (
                                    <TableRow key={item.id}>
                                        <TableCell>
                                            <p className="font-medium">
                                                {item.product_name ??
                                                    item.description ??
                                                    '-'}
                                            </p>
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {item.quantity}
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {formatCurrency(item.unit_price, {
                                                currency: bill.currency,
                                            })}
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {formatCurrency(item.line_total, {
                                                currency: bill.currency,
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
