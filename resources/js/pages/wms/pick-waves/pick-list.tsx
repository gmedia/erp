'use client';

import { useQuery } from '@tanstack/react-query';
import { ArrowLeft, Printer } from 'lucide-react';
import { Helmet } from 'react-helmet-async';
import { useNavigate, useParams } from 'react-router-dom';

import { PageHeader } from '@/components/common/PageHeader';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import type { PickListDocument } from '@/components/wms/wms-types';
import { useTranslation } from '@/contexts/i18n-context';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import { parseApiError } from '@/utils/errorHandling';

export default function WmsPickListPage() {
    const { t } = useTranslation();
    const navigate = useNavigate();
    const { waveUlid = '' } = useParams();

    const document = useQuery({
        queryKey: ['wms-pick-list', waveUlid],
        queryFn: async () => {
            const { data } = await axios.get<{ data: PickListDocument }>(
                `/api/warehouse-pick-waves/${waveUlid}/pick-list`,
            );

            return data.data;
        },
        enabled: waveUlid !== '',
    });

    const pickList = document.data;

    return (
        <AppLayout>
            <Helmet>
                <title>
                    {pickList
                        ? `${t('page.wms_pick_list.title')} — ${pickList.wave.wave_number}`
                        : t('page.wms_pick_list.title')}
                </title>
            </Helmet>

            <div className="space-y-6 p-4 md:p-6 print:p-0">
                <PageHeader
                    title={
                        pickList
                            ? `${t('page.wms_pick_list.title')} ${pickList.wave.wave_number}`
                            : t('page.wms_pick_list.title')
                    }
                    description={t('page.wms_pick_list.description')}
                    className="print:hidden"
                    actions={
                        <>
                            <Button
                                variant="secondary"
                                onClick={() => navigate('/wms/pick-waves')}
                            >
                                <ArrowLeft className="size-3.5" />
                                {t('common.back')}
                            </Button>
                            <Button onClick={() => window.print()}>
                                <Printer className="size-3.5" />
                                {t('page.wms_pick_list.print')}
                            </Button>
                        </>
                    }
                />

                {document.isLoading && (
                    <div className="space-y-3">
                        <Skeleton className="h-24 w-full" />
                        <Skeleton className="h-48 w-full" />
                    </div>
                )}

                {document.isError && (
                    <Alert variant="destructive">
                        <AlertTitle>
                            {t('page.wms_pick_list.load_error')}
                        </AlertTitle>
                        <AlertDescription className="flex items-center justify-between gap-2">
                            <span>{parseApiError(document.error).message}</span>
                            <Button
                                size="sm"
                                variant="secondary"
                                onClick={() => void document.refetch()}
                            >
                                {t('page.wms_pick_list.retry')}
                            </Button>
                        </AlertDescription>
                    </Alert>
                )}

                {!document.isLoading && !document.isError && !pickList && (
                    <p className="rounded-xl bg-card p-6 text-center text-sm text-muted-foreground">
                        {t('page.wms_pick_list.empty')}
                    </p>
                )}

                {pickList && (
                    <div className="space-y-4">
                        <div className="grid gap-3 rounded-xl bg-card p-4 text-sm sm:grid-cols-2 lg:grid-cols-4">
                            <div>
                                <div className="text-muted-foreground">
                                    {t('page.wms_pick_waves.warehouse')}
                                </div>
                                <div className="font-medium">
                                    {pickList.wave.warehouse?.name ?? '—'}
                                </div>
                            </div>
                            <div>
                                <div className="text-muted-foreground">
                                    {t('page.wms_pick_waves.picking_mode')}
                                </div>
                                <div className="font-medium">
                                    {t(
                                        `page.wms_pick_waves.mode_${pickList.wave.picking_mode}`,
                                    )}
                                </div>
                            </div>
                            <div>
                                <div className="text-muted-foreground">
                                    {t('page.wms_pick_waves.status')}
                                </div>
                                <div className="font-medium">
                                    <Badge variant="info">
                                        {t(
                                            `page.wms_pick_waves.status_${pickList.wave.status}`,
                                        )}
                                    </Badge>
                                </div>
                            </div>
                            <div>
                                <div className="text-muted-foreground">
                                    {t('page.wms_pick_list.generated_at')}
                                </div>
                                <div className="font-medium tabular-nums">
                                    {new Date(
                                        pickList.generated_at,
                                    ).toLocaleString()}
                                </div>
                            </div>
                        </div>

                        <div className="rounded-xl bg-card p-2">
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead className="w-12">
                                            {t('page.wms_pick_list.sequence')}
                                        </TableHead>
                                        <TableHead>
                                            {t('page.wms_pick_list.bin')}
                                        </TableHead>
                                        <TableHead>
                                            {t('page.wms_pick_list.product')}
                                        </TableHead>
                                        <TableHead>
                                            {t('page.wms_pick_list.lot')}
                                        </TableHead>
                                        <TableHead className="text-right">
                                            {t('page.wms_pick_list.quantity')}
                                        </TableHead>
                                        <TableHead>
                                            {t(
                                                'page.wms_pick_list.allocations',
                                            )}
                                        </TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {pickList.tasks.map((task) => (
                                        <TableRow key={task.ulid}>
                                            <TableCell className="tabular-nums">
                                                {task.pick_sequence}
                                            </TableCell>
                                            <TableCell>
                                                <div className="font-medium">
                                                    {task.source_bin?.code ??
                                                        '—'}
                                                </div>
                                                <div className="text-xs text-muted-foreground">
                                                    {task.source_bin?.zone ??
                                                        ''}{' '}
                                                    {task.source_bin?.rack ??
                                                        ''}
                                                </div>
                                            </TableCell>
                                            <TableCell>
                                                <div className="font-medium">
                                                    {task.product?.name ?? '—'}
                                                </div>
                                                <div className="text-xs text-muted-foreground">
                                                    {task.product?.code ?? ''}
                                                </div>
                                            </TableCell>
                                            <TableCell>
                                                {task.lot?.lot_number ?? '—'}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                {task.requested_qty}
                                            </TableCell>
                                            <TableCell>
                                                {(task.allocations ?? [])
                                                    .length === 0 ? (
                                                    <span className="text-muted-foreground">
                                                        —
                                                    </span>
                                                ) : (
                                                    <div className="space-y-1">
                                                        {(
                                                            task.allocations ??
                                                            []
                                                        ).map((allocation) => (
                                                            <div
                                                                key={
                                                                    allocation.ulid
                                                                }
                                                                className="text-xs"
                                                            >
                                                                <span className="font-medium">
                                                                    {allocation
                                                                        .delivery_order
                                                                        ?.delivery_number ??
                                                                        '—'}
                                                                </span>{' '}
                                                                ·{' '}
                                                                {
                                                                    allocation.allocated_qty
                                                                }{' '}
                                                                →{' '}
                                                                {allocation
                                                                    .target_staging_bin
                                                                    ?.code ??
                                                                    '—'}
                                                            </div>
                                                        ))}
                                                    </div>
                                                )}
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </div>

                        <div className="flex flex-wrap gap-6 rounded-xl bg-card p-4 text-sm">
                            <div>
                                {t('page.wms_pick_list.total_tasks')}:{' '}
                                <span className="font-semibold tabular-nums">
                                    {pickList.totals.tasks}
                                </span>
                            </div>
                            <div>
                                {t('page.wms_pick_list.total_allocations')}:{' '}
                                <span className="font-semibold tabular-nums">
                                    {pickList.totals.allocations}
                                </span>
                            </div>
                            <div>
                                {t('page.wms_pick_list.total_requested')}:{' '}
                                <span className="font-semibold tabular-nums">
                                    {pickList.totals.requested_qty}
                                </span>
                            </div>
                            <div>
                                {t('page.wms_pick_list.total_picked')}:{' '}
                                <span className="font-semibold tabular-nums">
                                    {pickList.totals.picked_qty}
                                </span>
                            </div>
                        </div>
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
