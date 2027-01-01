'use client';

import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import { PageBanner } from '@/components/common/PageBanner';
import { PageHeader } from '@/components/common/PageHeader';
import { ViewField } from '@/components/common/ViewField';
import { PurchaseRfqAwardDialog } from '@/components/purchase-rfqs/PurchaseRfqAwardDialog';
import { PurchaseRfqCancelDialog } from '@/components/purchase-rfqs/PurchaseRfqCancelDialog';
import {
    PurchaseRfqStatusBadge,
    SupplierStatusBadge,
} from '@/components/purchase-rfqs/PurchaseRfqColumns';
import { PurchaseRfqComparisonTable } from '@/components/purchase-rfqs/PurchaseRfqComparisonTable';
import { PurchaseRfqFormDialog } from '@/components/purchase-rfqs/PurchaseRfqFormDialog';
import { PurchaseRfqQuoteDialog } from '@/components/purchase-rfqs/PurchaseRfqQuoteDialog';
import type {
    PurchaseRfq,
    PurchaseRfqSupplier,
} from '@/components/purchase-rfqs/types';
import {
    usePurchaseRfqComparison,
    usePurchaseRfqDetail,
    usePurchaseRfqMutations,
} from '@/components/purchase-rfqs/usePurchaseRfqs';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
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
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import { formatCurrency, formatDate, formatDateTime } from '@/utils/formatters';
import {
    ArrowLeft,
    Ban,
    Pencil,
    RefreshCw,
    Send,
    Trash2,
    Trophy,
} from 'lucide-react';
import { useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { Link, useNavigate, useParams } from 'react-router-dom';

export default function PurchaseRfqDetailPage() {
    const params = useParams<{ ulid: string }>();
    const ulid = typeof params.ulid === 'string' ? params.ulid : undefined;
    const { t } = useTranslation();
    const { can } = usePermissions();
    const navigate = useNavigate();
    const detailQuery = usePurchaseRfqDetail(ulid);
    const comparisonQuery = usePurchaseRfqComparison(ulid);
    const mutations = usePurchaseRfqMutations();
    const [editOpen, setEditOpen] = useState(false);
    const [quoteSupplier, setQuoteSupplier] =
        useState<PurchaseRfqSupplier | null>(null);
    const [awardOpen, setAwardOpen] = useState(false);
    const [cancelOpen, setCancelOpen] = useState(false);
    const [deleteOpen, setDeleteOpen] = useState(false);

    const rfq = detailQuery.data;
    const canEdit = can('purchase_rfq.edit');
    const canAward = can('purchase_rfq.award');
    const canDelete = can('purchase_rfq.delete');

    if (detailQuery.isLoading) {
        return (
            <AppLayout
                breadcrumbs={[
                    {
                        title: t('purchase_rfq.ui.title'),
                        href: '/purchase-rfqs',
                    },
                ]}
            >
                <div className="space-y-3 p-4">
                    <Skeleton className="h-8 w-1/3" />
                    <Skeleton className="h-24 w-full" />
                    <Skeleton className="h-48 w-full" />
                </div>
            </AppLayout>
        );
    }

    if (detailQuery.isError || !rfq) {
        return (
            <AppLayout
                breadcrumbs={[
                    {
                        title: t('purchase_rfq.ui.title'),
                        href: '/purchase-rfqs',
                    },
                ]}
            >
                <div className="space-y-3 p-4">
                    <PageBanner
                        tone="destructive"
                        title={t('purchase_rfq.ui.detail_load_error')}
                        action={
                            <Link
                                to="/purchase-rfqs"
                                className="text-sm font-medium underline-offset-2 hover:underline"
                            >
                                {t('purchase_rfq.ui.back_to_list')}
                            </Link>
                        }
                    />
                </div>
            </AppLayout>
        );
    }

    const isDraft = rfq.status === 'draft';
    const canEditRfq = isDraft && canEdit;
    const canSend = isDraft && canEdit;
    const canCancel =
        ['draft', 'sent', 'evaluating'].includes(rfq.status) && canEdit;
    const canAwardRfq = ['sent', 'evaluating'].includes(rfq.status) && canAward;
    const canQuote = ['sent', 'evaluating'].includes(rfq.status) && canEdit;

    return (
        <>
            <Helmet>
                <title>{`${rfq.number} — ${t('purchase_rfq.ui.title')}`}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    {
                        title: t('purchase_rfq.ui.title'),
                        href: '/purchase-rfqs',
                    },
                    {
                        title: rfq.number,
                        href: `/purchase-rfqs/${rfq.ulid}`,
                    },
                ]}
            >
                <div className="flex w-full flex-col gap-4 p-4 max-md:gap-3 max-md:px-2 max-md:py-1">
                    <PageHeader
                        title={
                            <span className="flex flex-wrap items-center gap-2">
                                {rfq.number}
                                <PurchaseRfqStatusBadge status={rfq.status} />
                            </span>
                        }
                        description={rfq.title}
                        actions={
                            <>
                                <Button
                                    type="button"
                                    variant="secondary"
                                    onClick={() => {
                                        void detailQuery.refetch();
                                        void comparisonQuery.refetch();
                                    }}
                                    disabled={
                                        detailQuery.isFetching ||
                                        comparisonQuery.isFetching
                                    }
                                >
                                    <RefreshCw className="size-3.5" />
                                    {t('purchase_rfq.ui.refresh')}
                                </Button>
                                {canEditRfq ? (
                                    <Button
                                        type="button"
                                        variant="secondary"
                                        onClick={() => setEditOpen(true)}
                                    >
                                        <Pencil className="size-3.5" />
                                        {t('purchase_rfq.ui.action.edit')}
                                    </Button>
                                ) : null}
                                {canSend ? (
                                    <Button
                                        type="button"
                                        onClick={() =>
                                            void mutations.send.mutateAsync(
                                                rfq.ulid,
                                            )
                                        }
                                        disabled={mutations.send.isPending}
                                    >
                                        <Send className="size-3.5" />
                                        {mutations.send.isPending
                                            ? t(
                                                  'purchase_rfq.ui.action.sending',
                                              )
                                            : t('purchase_rfq.ui.action.send')}
                                    </Button>
                                ) : null}
                                {canAwardRfq ? (
                                    <Button
                                        type="button"
                                        onClick={() => setAwardOpen(true)}
                                    >
                                        <Trophy className="size-3.5" />
                                        {t('purchase_rfq.ui.action.award')}
                                    </Button>
                                ) : null}
                                {canCancel ? (
                                    <Button
                                        type="button"
                                        variant="destructive-soft"
                                        onClick={() => setCancelOpen(true)}
                                    >
                                        <Ban className="size-3.5" />
                                        {t('purchase_rfq.ui.action.cancel')}
                                    </Button>
                                ) : null}
                                {isDraft && canDelete ? (
                                    <Button
                                        type="button"
                                        variant="destructive-soft"
                                        onClick={() => setDeleteOpen(true)}
                                    >
                                        <Trash2 className="size-3.5" />
                                        {t('purchase_rfq.ui.action.delete')}
                                    </Button>
                                ) : null}
                            </>
                        }
                    />

                    <Link
                        to="/purchase-rfqs"
                        className="inline-flex w-fit items-center gap-1 text-sm text-muted-foreground hover:text-foreground"
                    >
                        <ArrowLeft className="size-3.5" />
                        {t('purchase_rfq.ui.back_to_list')}
                    </Link>

                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">
                                {t('purchase_rfq.ui.detail.overview')}
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                            <ViewField
                                label={t('purchase_rfq.ui.column.status')}
                                value={
                                    <PurchaseRfqStatusBadge
                                        status={rfq.status}
                                    />
                                }
                            />
                            <ViewField
                                label={t('purchase_rfq.ui.detail.due_date')}
                                value={formatDate(rfq.due_date, {
                                    fallback: '—',
                                })}
                            />
                            <ViewField
                                label={t('purchase_rfq.ui.detail.currency')}
                                value={rfq.currency_code}
                            />
                            <ViewField
                                label={t('purchase_rfq.ui.detail.branch')}
                                value={rfq.branch?.name ?? '—'}
                            />
                            <ViewField
                                label={t(
                                    'purchase_rfq.ui.detail.purchase_request',
                                )}
                                value={rfq.purchase_request?.pr_number ?? '—'}
                            />
                            <ViewField
                                label={t('purchase_rfq.ui.detail.sent_at')}
                                value={
                                    rfq.sent_at
                                        ? formatDateTime(rfq.sent_at)
                                        : '—'
                                }
                            />
                            {rfq.awarded_at ? (
                                <ViewField
                                    label={t(
                                        'purchase_rfq.ui.detail.awarded_at',
                                    )}
                                    value={formatDateTime(rfq.awarded_at)}
                                />
                            ) : null}
                            {rfq.awarded_supplier ? (
                                <ViewField
                                    label={t(
                                        'purchase_rfq.ui.detail.awarded_supplier',
                                    )}
                                    value={rfq.awarded_supplier.name}
                                />
                            ) : null}
                            {rfq.awarded_purchase_order ? (
                                <ViewField
                                    label={t(
                                        'purchase_rfq.ui.detail.awarded_po',
                                    )}
                                    value={
                                        rfq.awarded_purchase_order.ulid ? (
                                            <Link
                                                to={`/purchase-orders/${rfq.awarded_purchase_order.ulid}`}
                                                className="font-medium text-info underline-offset-2 hover:underline"
                                            >
                                                {rfq.awarded_purchase_order
                                                    .po_number ??
                                                    rfq.awarded_purchase_order
                                                        .ulid}
                                            </Link>
                                        ) : (
                                            (rfq.awarded_purchase_order
                                                .po_number ?? '—')
                                        )
                                    }
                                />
                            ) : null}
                            {rfq.cancelled_at ? (
                                <ViewField
                                    label={t(
                                        'purchase_rfq.ui.detail.cancelled_at',
                                    )}
                                    value={formatDateTime(rfq.cancelled_at)}
                                />
                            ) : null}
                            {rfq.cancellation_reason ? (
                                <ViewField
                                    label={t(
                                        'purchase_rfq.ui.detail.cancellation_reason',
                                    )}
                                    value={rfq.cancellation_reason}
                                />
                            ) : null}
                            {rfq.notes ? (
                                <ViewField
                                    label={t('purchase_rfq.ui.detail.notes')}
                                    value={rfq.notes}
                                />
                            ) : null}
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">
                                {t('purchase_rfq.ui.detail.items')}
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            {(rfq.items ?? []).length === 0 ? (
                                <p className="text-sm text-muted-foreground">
                                    {t('purchase_rfq.ui.detail.no_items')}
                                </p>
                            ) : (
                                <div className="overflow-x-auto">
                                    <Table className="min-w-[560px]">
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead>
                                                    {t(
                                                        'purchase_rfq.ui.detail.description',
                                                    )}
                                                </TableHead>
                                                <TableHead className="text-right">
                                                    {t(
                                                        'purchase_rfq.ui.detail.quantity',
                                                    )}
                                                </TableHead>
                                                <TableHead className="text-right">
                                                    {t(
                                                        'purchase_rfq.ui.detail.target_price',
                                                    )}
                                                </TableHead>
                                                <TableHead>
                                                    {t(
                                                        'purchase_rfq.ui.detail.item_notes',
                                                    )}
                                                </TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {(rfq.items ?? []).map((item) => (
                                                <TableRow key={item.id}>
                                                    <TableCell>
                                                        <div className="font-medium">
                                                            {item.description}
                                                        </div>
                                                        {item.product ? (
                                                            <div className="text-xs text-muted-foreground">
                                                                {
                                                                    item.product
                                                                        .name
                                                                }
                                                            </div>
                                                        ) : null}
                                                    </TableCell>
                                                    <TableCell className="text-right tabular-nums">
                                                        {item.quantity}
                                                        {item.unit
                                                            ? ` ${item.unit.name}`
                                                            : ''}
                                                    </TableCell>
                                                    <TableCell className="text-right tabular-nums">
                                                        {item.target_unit_price !==
                                                        null
                                                            ? formatCurrency(
                                                                  item.target_unit_price,
                                                                  {
                                                                      currency:
                                                                          rfq.currency_code,
                                                                  },
                                                              )
                                                            : '—'}
                                                    </TableCell>
                                                    <TableCell className="text-xs text-muted-foreground">
                                                        {item.notes ?? '—'}
                                                    </TableCell>
                                                </TableRow>
                                            ))}
                                        </TableBody>
                                    </Table>
                                </div>
                            )}
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">
                                {t('purchase_rfq.ui.detail.suppliers')}
                            </CardTitle>
                            <CardDescription>
                                {t('purchase_rfq.ui.detail.quotes')}
                            </CardDescription>
                        </CardHeader>
                        <CardContent>
                            {(rfq.suppliers ?? []).length === 0 ? (
                                <p className="text-sm text-muted-foreground">
                                    {t('purchase_rfq.ui.detail.no_suppliers')}
                                </p>
                            ) : (
                                <div className="overflow-x-auto">
                                    <Table className="min-w-[620px]">
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead>
                                                    {t(
                                                        'purchase_rfq.ui.detail.supplier',
                                                    )}
                                                </TableHead>
                                                <TableHead>
                                                    {t(
                                                        'purchase_rfq.ui.detail.supplier_status',
                                                    )}
                                                </TableHead>
                                                <TableHead>
                                                    {t(
                                                        'purchase_rfq.ui.detail.invited_at',
                                                    )}
                                                </TableHead>
                                                <TableHead>
                                                    {t(
                                                        'purchase_rfq.ui.detail.responded_at',
                                                    )}
                                                </TableHead>
                                                <TableHead>
                                                    {t(
                                                        'purchase_rfq.ui.detail.item_notes',
                                                    )}
                                                </TableHead>
                                                {canQuote ? (
                                                    <TableHead className="text-right">
                                                        {t(
                                                            'purchase_rfq.ui.column.actions',
                                                        )}
                                                    </TableHead>
                                                ) : null}
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {(rfq.suppliers ?? []).map(
                                                (supplier) => (
                                                    <TableRow key={supplier.id}>
                                                        <TableCell className="font-medium">
                                                            {supplier.supplier
                                                                ?.name ??
                                                                `#${supplier.supplier_id}`}
                                                        </TableCell>
                                                        <TableCell>
                                                            <SupplierStatusBadge
                                                                status={
                                                                    supplier.status
                                                                }
                                                            />
                                                        </TableCell>
                                                        <TableCell className="text-xs text-muted-foreground">
                                                            {supplier.invited_at
                                                                ? formatDateTime(
                                                                      supplier.invited_at,
                                                                  )
                                                                : '—'}
                                                        </TableCell>
                                                        <TableCell className="text-xs text-muted-foreground">
                                                            {supplier.responded_at
                                                                ? formatDateTime(
                                                                      supplier.responded_at,
                                                                  )
                                                                : '—'}
                                                        </TableCell>
                                                        <TableCell className="text-xs text-muted-foreground">
                                                            {supplier.notes ??
                                                                '—'}
                                                        </TableCell>
                                                        {canQuote ? (
                                                            <TableCell className="text-right">
                                                                <Button
                                                                    type="button"
                                                                    variant="secondary"
                                                                    size="sm"
                                                                    onClick={() =>
                                                                        setQuoteSupplier(
                                                                            supplier,
                                                                        )
                                                                    }
                                                                >
                                                                    {t(
                                                                        'purchase_rfq.ui.comparison.edit_quotes',
                                                                    )}
                                                                </Button>
                                                            </TableCell>
                                                        ) : null}
                                                    </TableRow>
                                                ),
                                            )}
                                        </TableBody>
                                    </Table>
                                </div>
                            )}
                        </CardContent>
                    </Card>

                    <PurchaseRfqComparisonTable
                        rfq={rfq}
                        comparison={comparisonQuery.data}
                        isLoading={comparisonQuery.isLoading}
                        errorMessage={
                            comparisonQuery.isError
                                ? t('purchase_rfq.ui.comparison.load_error')
                                : ''
                        }
                        canEditQuotes={canQuote}
                        onEditQuotes={(supplier) => setQuoteSupplier(supplier)}
                    />
                </div>
            </AppLayout>

            {editOpen ? (
                <PurchaseRfqFormDialog
                    rfq={rfq}
                    onClose={() => setEditOpen(false)}
                    onSubmit={async (payload) => {
                        await mutations.update.mutateAsync({
                            ulid: rfq.ulid,
                            payload,
                        });
                        setEditOpen(false);
                    }}
                />
            ) : null}

            {quoteSupplier ? (
                <PurchaseRfqQuoteDialog
                    rfq={rfq}
                    supplier={quoteSupplier}
                    onClose={() => setQuoteSupplier(null)}
                    onSubmit={async (payload) => {
                        await mutations.recordQuote.mutateAsync({
                            ulid: rfq.ulid,
                            payload,
                        });
                    }}
                />
            ) : null}

            {awardOpen ? (
                <PurchaseRfqAwardDialog
                    rfq={rfq}
                    comparison={comparisonQuery.data}
                    onClose={() => setAwardOpen(false)}
                    onSubmit={async (payload) => {
                        await mutations.award.mutateAsync({
                            ulid: rfq.ulid,
                            payload,
                        });
                        setAwardOpen(false);
                    }}
                />
            ) : null}

            {cancelOpen ? (
                <PurchaseRfqCancelDialog
                    onClose={() => setCancelOpen(false)}
                    onSubmit={async (reason) => {
                        await mutations.cancel.mutateAsync({
                            ulid: rfq.ulid,
                            reason,
                        });
                        setCancelOpen(false);
                    }}
                />
            ) : null}

            <DeleteConfirmationDialog<PurchaseRfq>
                open={deleteOpen}
                onOpenChange={setDeleteOpen}
                item={rfq}
                isLoading={mutations.remove.isPending}
                getDeleteMessage={(item) =>
                    `${t('purchase_rfq.ui.action.delete')} ${item.number}?`
                }
                onConfirm={() => {
                    void (async () => {
                        try {
                            await mutations.remove.mutateAsync(rfq.ulid);
                            setDeleteOpen(false);
                            void navigate('/purchase-rfqs');
                        } catch {
                            // Toast sudah ditangani mutation.
                        }
                    })();
                }}
            />
        </>
    );
}
