'use client';

import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import { PageBanner } from '@/components/common/PageBanner';
import { PageHeader } from '@/components/common/PageHeader';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Progress } from '@/components/ui/progress';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/i18n-context';
import { useIsMobile } from '@/hooks/use-mobile';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import { handleApiError } from '@/utils/errorHandling';
import {
    formatCurrency,
    formatDate,
    formatDateTime,
    formatNumber,
} from '@/utils/formatters';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ArrowLeft, Ban, Play, Send } from 'lucide-react';
import { useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { toast } from 'sonner';
import { BlanketAgreementStatusBadge } from './BlanketAgreementColumns';
import { CloseBlanketAgreementDialog } from './CloseBlanketAgreementDialog';
import { ReleaseBlanketAgreementDialog } from './ReleaseBlanketAgreementDialog';
import {
    BLANKET_AGREEMENT_ENDPOINT,
    BLANKET_AGREEMENT_QUERY_KEY,
    consumptionPercent,
    ui,
    type BlanketAgreement,
    type BlanketAgreementItem,
    type BlanketAgreementRelease,
    type PaginatedResponse,
} from './blanket-agreements-types';

export default function BlanketAgreementDetailPage() {
    const { ulid = '' } = useParams<{ ulid: string }>();
    const { t } = useTranslation();
    const { can } = usePermissions();
    const isMobile = useIsMobile();
    const navigate = useNavigate();
    const queryClient = useQueryClient();

    const canView = can('blanket_agreement');
    const canActivate = can('blanket_agreement.activate');
    const canRelease = can('blanket_agreement.release');
    const canClose = can('blanket_agreement.close');
    const canDelete = can('blanket_agreement.delete');

    const [releaseOpen, setReleaseOpen] = useState(false);
    const [closeOpen, setCloseOpen] = useState(false);
    const [deleteOpen, setDeleteOpen] = useState(false);
    const [releasePage, setReleasePage] = useState(1);

    const detailQuery = useQuery({
        queryKey: [...BLANKET_AGREEMENT_QUERY_KEY, 'detail', ulid],
        enabled: canView && ulid !== '',
        queryFn: async () => {
            const response = await axios.get<{ data: BlanketAgreement }>(
                `${BLANKET_AGREEMENT_ENDPOINT}/${ulid}`,
            );

            return response.data.data;
        },
    });

    const releasesQuery = useQuery({
        queryKey: [
            ...BLANKET_AGREEMENT_QUERY_KEY,
            'releases',
            ulid,
            releasePage,
        ],
        enabled: canView && ulid !== '',
        queryFn: async () => {
            const response = await axios.get<
                PaginatedResponse<BlanketAgreementRelease>
            >(`${BLANKET_AGREEMENT_ENDPOINT}/${ulid}/releases`, {
                params: { page: releasePage, per_page: 15 },
            });

            return response.data;
        },
    });

    const invalidate = async () => {
        await queryClient.invalidateQueries({
            queryKey: BLANKET_AGREEMENT_QUERY_KEY,
        });
    };

    const activateMutation = useMutation({
        mutationFn: async () =>
            axios.post<{ data: BlanketAgreement }>(
                `${BLANKET_AGREEMENT_ENDPOINT}/${ulid}/activate`,
            ),
        onSuccess: async (response) => {
            const agreement = response.data?.data;
            toast.success(
                ui(t, 'toast.activated', {
                    number: agreement?.number ?? '',
                }),
            );
            await invalidate();
        },
        onError: (error) =>
            handleApiError(error, ui(t, 'toast.activate_failed')),
    });

    const releaseMutation = useMutation({
        mutationFn: async (payload: Record<string, unknown>) =>
            axios.post<{ data: BlanketAgreementRelease }>(
                `${BLANKET_AGREEMENT_ENDPOINT}/${ulid}/release`,
                payload,
            ),
        onSuccess: async (response) => {
            const release = response.data?.data;
            toast.success(
                ui(t, 'toast.released', {
                    po: release?.po_number ?? '',
                }),
            );
            setReleaseOpen(false);
            setReleasePage(1);
            await invalidate();
        },
        onError: (error) =>
            handleApiError(error, ui(t, 'toast.release_failed')),
    });

    const closeMutation = useMutation({
        mutationFn: async (reason: string) =>
            axios.post<{ data: BlanketAgreement }>(
                `${BLANKET_AGREEMENT_ENDPOINT}/${ulid}/close`,
                { reason },
            ),
        onSuccess: async (response) => {
            const agreement = response.data?.data;
            toast.success(
                ui(t, 'toast.closed', {
                    number: agreement?.number ?? '',
                }),
            );
            setCloseOpen(false);
            await invalidate();
        },
        onError: (error) => handleApiError(error, ui(t, 'toast.close_failed')),
    });

    const deleteMutation = useMutation({
        mutationFn: async () => {
            await axios.delete(`${BLANKET_AGREEMENT_ENDPOINT}/${ulid}`);
        },
        onSuccess: async () => {
            toast.success(ui(t, 'toast.deleted'));
            setDeleteOpen(false);
            await queryClient.invalidateQueries({
                queryKey: [...BLANKET_AGREEMENT_QUERY_KEY, 'list'],
            });
            await navigate('/blanket-agreements');
        },
        onError: (error) => handleApiError(error, ui(t, 'toast.delete_failed')),
    });

    if (!canView) {
        return (
            <>
                <Helmet>
                    <title>{ui(t, 'title')}</title>
                </Helmet>
                <AppLayout
                    breadcrumbs={[
                        {
                            title: t('menu.blanket_agreements'),
                            href: '/blanket-agreements',
                        },
                    ]}
                >
                    <div className="p-4 max-md:p-2">
                        <PageBanner
                            tone="warning"
                            title={ui(t, 'no_permission')}
                        />
                    </div>
                </AppLayout>
            </>
        );
    }

    if (detailQuery.isLoading) {
        return (
            <>
                <Helmet>
                    <title>{ui(t, 'detail.loading')}</title>
                </Helmet>
                <AppLayout
                    breadcrumbs={[
                        {
                            title: t('menu.blanket_agreements'),
                            href: '/blanket-agreements',
                        },
                    ]}
                >
                    <div className="p-4 max-md:p-2">
                        <p className="text-sm text-muted-foreground">
                            {ui(t, 'detail.loading')}
                        </p>
                    </div>
                </AppLayout>
            </>
        );
    }

    if (detailQuery.isError || !detailQuery.data) {
        return (
            <>
                <Helmet>
                    <title>{ui(t, 'title')}</title>
                </Helmet>
                <AppLayout
                    breadcrumbs={[
                        {
                            title: t('menu.blanket_agreements'),
                            href: '/blanket-agreements',
                        },
                    ]}
                >
                    <div className="space-y-3 p-4 max-md:p-2">
                        <PageBanner
                            tone="destructive"
                            title={ui(t, 'detail.load_error')}
                        />
                        <Button
                            variant="secondary"
                            onClick={() => navigate('/blanket-agreements')}
                        >
                            <ArrowLeft className="size-3.5" />
                            {ui(t, 'action.back')}
                        </Button>
                    </div>
                </AppLayout>
            </>
        );
    }

    const agreement = detailQuery.data;
    const items = agreement.items ?? [];
    const releases = releasesQuery.data?.data ?? [];
    const releaseMeta = releasesQuery.data?.meta;
    const releaseLastPage = releaseMeta?.last_page ?? 1;
    const percent = consumptionPercent(
        agreement.committed_amount,
        agreement.max_amount,
    );
    const canActivateNow = canActivate && agreement.status === 'draft';
    const canReleaseNow = canRelease && agreement.status === 'active';
    const canCloseNow =
        canClose &&
        ['active', 'exhausted', 'expired'].includes(agreement.status);
    const canDeleteNow = canDelete && agreement.status === 'draft';

    const renderItemCard = (item: BlanketAgreementItem) => (
        <div
            key={item.id}
            className="space-y-2 rounded-xl bg-card p-3"
            data-testid="blanket-agreement-item-card"
        >
            <div className="min-w-0">
                <p className="font-medium text-foreground">
                    {item.product?.name ?? item.description}
                </p>
                <p className="text-xs text-muted-foreground">
                    {item.description}
                </p>
            </div>
            <dl className="grid grid-cols-2 gap-2 text-sm">
                <div>
                    <dt className="text-xs text-muted-foreground">
                        {ui(t, 'detail.item_price')}
                    </dt>
                    <dd className="tabular-nums">
                        {formatCurrency(item.agreed_unit_price, {
                            currency: agreement.currency_code,
                        })}
                    </dd>
                </div>
                <div>
                    <dt className="text-xs text-muted-foreground">
                        {ui(t, 'detail.item_remaining')}
                    </dt>
                    <dd className="tabular-nums">
                        {formatNumber(item.remaining_qty, {
                            maximumFractionDigits: 4,
                        })}
                    </dd>
                </div>
                <div>
                    <dt className="text-xs text-muted-foreground">
                        {ui(t, 'detail.item_contracted')}
                    </dt>
                    <dd className="tabular-nums">
                        {formatNumber(item.contracted_qty, {
                            maximumFractionDigits: 4,
                        })}
                    </dd>
                </div>
                <div>
                    <dt className="text-xs text-muted-foreground">
                        {ui(t, 'detail.item_released')}
                    </dt>
                    <dd className="tabular-nums">
                        {formatNumber(item.released_qty, {
                            maximumFractionDigits: 4,
                        })}
                    </dd>
                </div>
            </dl>
        </div>
    );

    const renderReleaseCard = (release: BlanketAgreementRelease) => (
        <div
            key={release.id}
            className="space-y-1.5 rounded-xl bg-card p-3"
            data-testid="blanket-agreement-release-card"
        >
            <div className="flex items-start justify-between gap-2">
                <span className="text-sm font-medium tabular-nums">
                    {formatDate(release.release_date ?? release.released_at, {
                        fallback: '—',
                    })}
                </span>
                <span className="text-sm font-medium tabular-nums">
                    {formatCurrency(release.released_amount, {
                        currency: agreement.currency_code,
                    })}
                </span>
            </div>
            <div className="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                <span>{ui(t, 'detail.purchase_order')}:</span>
                {release.purchase_order_ulid ? (
                    <Link
                        to={`/purchase-orders?ulid=${release.purchase_order_ulid}`}
                        className="font-medium text-primary underline-offset-2 hover:underline"
                    >
                        {release.po_number ?? release.purchase_order_ulid}
                    </Link>
                ) : (
                    <span>—</span>
                )}
            </div>
            {release.released_by?.name ? (
                <p className="text-xs text-muted-foreground">
                    {ui(t, 'detail.released_by')}: {release.released_by.name}
                </p>
            ) : null}
            {release.notes ? (
                <p className="text-xs text-muted-foreground">{release.notes}</p>
            ) : null}
        </div>
    );

    return (
        <>
            <Helmet>
                <title>{`${agreement.number} - ${ui(t, 'title')}`}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    { title: t('menu.dashboard'), href: '/dashboard' },
                    {
                        title: t('menu.blanket_agreements'),
                        href: '/blanket-agreements',
                    },
                    {
                        title: agreement.number,
                        href: `/blanket-agreements/${agreement.ulid}`,
                    },
                ]}
            >
                <div className="flex w-full min-w-0 flex-col gap-4 p-4 max-md:gap-3 max-md:px-2 max-md:py-2">
                    <PageHeader
                        title={`${agreement.number} - ${agreement.title}`}
                        description={ui(t, 'detail.description')}
                        meta={
                            <div className="flex flex-wrap items-center gap-2">
                                <BlanketAgreementStatusBadge
                                    status={agreement.status}
                                />
                                <span>{agreement.supplier?.name ?? '—'}</span>
                                {agreement.branch?.name ? (
                                    <span>· {agreement.branch.name}</span>
                                ) : null}
                            </div>
                        }
                        actions={
                            <div className="flex flex-wrap items-center gap-2">
                                <Button
                                    variant="secondary"
                                    onClick={() =>
                                        navigate('/blanket-agreements')
                                    }
                                >
                                    <ArrowLeft className="size-3.5" />
                                    {ui(t, 'action.back')}
                                </Button>
                                {canActivateNow ? (
                                    <Button
                                        onClick={() =>
                                            activateMutation.mutate()
                                        }
                                        disabled={activateMutation.isPending}
                                        data-testid="blanket-agreement-activate"
                                    >
                                        <Play className="size-3.5" />
                                        {ui(t, 'action.activate')}
                                    </Button>
                                ) : null}
                                {canReleaseNow ? (
                                    <Button
                                        onClick={() => setReleaseOpen(true)}
                                        data-testid="blanket-agreement-release"
                                    >
                                        <Send className="size-3.5" />
                                        {ui(t, 'action.release')}
                                    </Button>
                                ) : null}
                                {canCloseNow ? (
                                    <Button
                                        variant="secondary"
                                        onClick={() => setCloseOpen(true)}
                                        data-testid="blanket-agreement-close"
                                    >
                                        <Ban className="size-3.5" />
                                        {ui(t, 'action.close')}
                                    </Button>
                                ) : null}
                                {canDeleteNow ? (
                                    <Button
                                        variant="destructive-soft"
                                        onClick={() => setDeleteOpen(true)}
                                        data-testid="blanket-agreement-delete"
                                    >
                                        {ui(t, 'action.delete')}
                                    </Button>
                                ) : null}
                            </div>
                        }
                    />

                    <div className="grid gap-3 lg:grid-cols-3">
                        <Card className="lg:col-span-2">
                            <CardHeader>
                                <CardTitle className="text-base">
                                    {ui(t, 'detail.consumption')}
                                </CardTitle>
                            </CardHeader>
                            <CardContent className="space-y-3">
                                {agreement.max_amount === null ? (
                                    <p className="text-sm text-muted-foreground">
                                        {ui(t, 'detail.no_cap')}
                                    </p>
                                ) : (
                                    <>
                                        <Progress value={percent} />
                                        <div className="flex flex-wrap justify-between gap-2 text-sm">
                                            <span className="tabular-nums">
                                                {ui(t, 'detail.committed')}:{' '}
                                                <strong>
                                                    {formatCurrency(
                                                        agreement.committed_amount,
                                                        {
                                                            currency:
                                                                agreement.currency_code,
                                                        },
                                                    )}
                                                </strong>
                                            </span>
                                            <span className="tabular-nums">
                                                {ui(t, 'detail.remaining')}:{' '}
                                                <strong>
                                                    {formatCurrency(
                                                        agreement.remaining_amount ??
                                                            '0',
                                                        {
                                                            currency:
                                                                agreement.currency_code,
                                                        },
                                                    )}
                                                </strong>
                                            </span>
                                            <span className="text-muted-foreground tabular-nums">
                                                {Math.round(percent)}%
                                            </span>
                                        </div>
                                    </>
                                )}
                            </CardContent>
                        </Card>

                        <Card>
                            <CardHeader>
                                <CardTitle className="text-base">
                                    {ui(t, 'detail.period')}
                                </CardTitle>
                            </CardHeader>
                            <CardContent className="space-y-1.5 text-sm">
                                <p className="tabular-nums">
                                    {formatDate(agreement.start_date, {
                                        fallback: '—',
                                    })}{' '}
                                    -{' '}
                                    {formatDate(agreement.end_date, {
                                        fallback: '—',
                                    })}
                                </p>
                                <p className="text-muted-foreground">
                                    {ui(t, 'detail.currency')}:{' '}
                                    {agreement.currency_code}
                                </p>
                                {agreement.activated_at ? (
                                    <p className="text-muted-foreground">
                                        {ui(t, 'detail.activated_at')}:{' '}
                                        {formatDateTime(agreement.activated_at)}
                                    </p>
                                ) : null}
                                {agreement.closed_at ? (
                                    <p className="text-muted-foreground">
                                        {ui(t, 'detail.closed_at')}:{' '}
                                        {formatDateTime(agreement.closed_at)}
                                    </p>
                                ) : null}
                                {agreement.close_reason ? (
                                    <p className="text-muted-foreground">
                                        {ui(t, 'detail.close_reason')}:{' '}
                                        {agreement.close_reason}
                                    </p>
                                ) : null}
                                {agreement.terms ? (
                                    <p className="text-muted-foreground">
                                        {ui(t, 'detail.terms')}:{' '}
                                        {agreement.terms}
                                    </p>
                                ) : null}
                                {agreement.notes ? (
                                    <p className="text-muted-foreground">
                                        {ui(t, 'detail.notes')}:{' '}
                                        {agreement.notes}
                                    </p>
                                ) : null}
                            </CardContent>
                        </Card>
                    </div>

                    <Tabs defaultValue="items" className="w-full">
                        <TabsList>
                            <TabsTrigger value="items">
                                {ui(t, 'detail.tab_items')}
                            </TabsTrigger>
                            <TabsTrigger value="releases">
                                {ui(t, 'detail.tab_releases')}
                            </TabsTrigger>
                        </TabsList>

                        <TabsContent value="items" className="space-y-3">
                            {items.length === 0 ? (
                                <p className="text-sm text-muted-foreground">
                                    {ui(t, 'detail.items_empty')}
                                </p>
                            ) : isMobile ? (
                                <div className="space-y-2">
                                    {items.map(renderItemCard)}
                                </div>
                            ) : (
                                <div className="overflow-x-auto rounded-xl bg-card p-2">
                                    <Table>
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead>
                                                    {ui(
                                                        t,
                                                        'detail.item_product',
                                                    )}
                                                </TableHead>
                                                <TableHead>
                                                    {ui(
                                                        t,
                                                        'detail.item_description',
                                                    )}
                                                </TableHead>
                                                <TableHead className="text-right">
                                                    {ui(t, 'detail.item_price')}
                                                </TableHead>
                                                <TableHead className="text-right">
                                                    {ui(
                                                        t,
                                                        'detail.item_contracted',
                                                    )}
                                                </TableHead>
                                                <TableHead className="text-right">
                                                    {ui(
                                                        t,
                                                        'detail.item_released',
                                                    )}
                                                </TableHead>
                                                <TableHead className="text-right">
                                                    {ui(
                                                        t,
                                                        'detail.item_remaining',
                                                    )}
                                                </TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {items.map((item) => (
                                                <TableRow key={item.id}>
                                                    <TableCell className="font-medium">
                                                        {item.product?.name ??
                                                            '—'}
                                                    </TableCell>
                                                    <TableCell className="max-w-72 truncate">
                                                        {item.description}
                                                    </TableCell>
                                                    <TableCell className="text-right tabular-nums">
                                                        {formatCurrency(
                                                            item.agreed_unit_price,
                                                            {
                                                                currency:
                                                                    agreement.currency_code,
                                                            },
                                                        )}
                                                    </TableCell>
                                                    <TableCell className="text-right tabular-nums">
                                                        {formatNumber(
                                                            item.contracted_qty,
                                                            {
                                                                maximumFractionDigits: 4,
                                                            },
                                                        )}
                                                    </TableCell>
                                                    <TableCell className="text-right tabular-nums">
                                                        {formatNumber(
                                                            item.released_qty,
                                                            {
                                                                maximumFractionDigits: 4,
                                                            },
                                                        )}
                                                    </TableCell>
                                                    <TableCell className="text-right tabular-nums">
                                                        {formatNumber(
                                                            item.remaining_qty,
                                                            {
                                                                maximumFractionDigits: 4,
                                                            },
                                                        )}
                                                    </TableCell>
                                                </TableRow>
                                            ))}
                                        </TableBody>
                                    </Table>
                                </div>
                            )}
                        </TabsContent>

                        <TabsContent value="releases" className="space-y-3">
                            {releasesQuery.isLoading ? (
                                <p className="text-sm text-muted-foreground">
                                    {ui(t, 'detail.loading')}
                                </p>
                            ) : releases.length === 0 ? (
                                <p className="text-sm text-muted-foreground">
                                    {ui(t, 'detail.releases_empty')}
                                </p>
                            ) : isMobile ? (
                                <div className="space-y-2">
                                    {releases.map(renderReleaseCard)}
                                </div>
                            ) : (
                                <div className="overflow-x-auto rounded-xl bg-card p-2">
                                    <Table>
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead>
                                                    {ui(
                                                        t,
                                                        'detail.release_date',
                                                    )}
                                                </TableHead>
                                                <TableHead>
                                                    {ui(
                                                        t,
                                                        'detail.purchase_order',
                                                    )}
                                                </TableHead>
                                                <TableHead className="text-right">
                                                    {ui(
                                                        t,
                                                        'detail.release_amount',
                                                    )}
                                                </TableHead>
                                                <TableHead>
                                                    {ui(
                                                        t,
                                                        'detail.released_by',
                                                    )}
                                                </TableHead>
                                                <TableHead>
                                                    {ui(t, 'detail.notes')}
                                                </TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {releases.map((release) => (
                                                <TableRow key={release.id}>
                                                    <TableCell className="tabular-nums">
                                                        {formatDate(
                                                            release.release_date ??
                                                                release.released_at,
                                                            { fallback: '—' },
                                                        )}
                                                    </TableCell>
                                                    <TableCell>
                                                        {release.purchase_order_ulid ? (
                                                            <Link
                                                                to={`/purchase-orders?ulid=${release.purchase_order_ulid}`}
                                                                className="font-medium text-primary underline-offset-2 hover:underline"
                                                            >
                                                                {release.po_number ??
                                                                    release.purchase_order_ulid}
                                                            </Link>
                                                        ) : (
                                                            '—'
                                                        )}
                                                    </TableCell>
                                                    <TableCell className="text-right tabular-nums">
                                                        {formatCurrency(
                                                            release.released_amount,
                                                            {
                                                                currency:
                                                                    agreement.currency_code,
                                                            },
                                                        )}
                                                    </TableCell>
                                                    <TableCell>
                                                        {release.released_by
                                                            ?.name ?? '—'}
                                                    </TableCell>
                                                    <TableCell className="max-w-64 truncate text-muted-foreground">
                                                        {release.notes ?? '—'}
                                                    </TableCell>
                                                </TableRow>
                                            ))}
                                        </TableBody>
                                    </Table>
                                </div>
                            )}

                            {releaseLastPage > 1 ? (
                                <div className="flex items-center justify-end gap-2">
                                    <Button
                                        variant="secondary"
                                        size="sm"
                                        disabled={releasePage <= 1}
                                        onClick={() =>
                                            setReleasePage((current) =>
                                                Math.max(1, current - 1),
                                            )
                                        }
                                    >
                                        {ui(t, 'action.previous')}
                                    </Button>
                                    <Badge variant="neutral">
                                        {releasePage} / {releaseLastPage}
                                    </Badge>
                                    <Button
                                        variant="secondary"
                                        size="sm"
                                        disabled={
                                            releasePage >= releaseLastPage
                                        }
                                        onClick={() =>
                                            setReleasePage((current) =>
                                                Math.min(
                                                    releaseLastPage,
                                                    current + 1,
                                                ),
                                            )
                                        }
                                    >
                                        {ui(t, 'action.next')}
                                    </Button>
                                </div>
                            ) : null}
                        </TabsContent>
                    </Tabs>
                </div>
            </AppLayout>

            {releaseOpen ? (
                <ReleaseBlanketAgreementDialog
                    agreement={agreement}
                    isSaving={releaseMutation.isPending}
                    onClose={() => setReleaseOpen(false)}
                    onSubmit={async (payload) => {
                        await releaseMutation.mutateAsync(payload);
                    }}
                />
            ) : null}

            {closeOpen ? (
                <CloseBlanketAgreementDialog
                    agreement={agreement}
                    isSaving={closeMutation.isPending}
                    onClose={() => setCloseOpen(false)}
                    onSubmit={async (reason) => {
                        await closeMutation.mutateAsync(reason);
                    }}
                />
            ) : null}

            <DeleteConfirmationDialog<BlanketAgreement>
                open={deleteOpen}
                onOpenChange={setDeleteOpen}
                item={deleteOpen ? agreement : null}
                onConfirm={() => deleteMutation.mutate()}
                isLoading={deleteMutation.isPending}
                title={ui(t, 'delete.title')}
                getDeleteMessage={(target) =>
                    ui(t, 'delete.description', { number: target.number })
                }
            />
        </>
    );
}
