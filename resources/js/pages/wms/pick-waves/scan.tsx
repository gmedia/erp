'use client';

import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { isAxiosError } from 'axios';
import { ArrowLeft, CheckCircle2, ScanBarcode } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { useNavigate, useParams } from 'react-router-dom';
import { toast } from 'sonner';

import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Progress } from '@/components/ui/progress';
import type { PickWave } from '@/components/wms/wms-types';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import { verifyPickScan } from '@/lib/wms-scan';
import { parseApiError } from '@/utils/errorHandling';

export default function WmsPickScannerPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const navigate = useNavigate();
    const queryClient = useQueryClient();
    const { waveUlid = '' } = useParams();

    const [binCode, setBinCode] = useState('');
    const [productCode, setProductCode] = useState('');
    const [lotNumber, setLotNumber] = useState('');
    const [pickedQty, setPickedQty] = useState('');

    const waveQuery = useQuery({
        queryKey: ['wms-pick-wave', waveUlid],
        queryFn: async () => {
            const { data } = await axios.get<{ data: PickWave }>(
                `/api/warehouse-pick-waves/${waveUlid}`,
            );

            return data.data;
        },
        enabled: waveUlid !== '',
    });

    const wave = waveQuery.data;
    const tasks = useMemo(
        () =>
            [...(wave?.tasks ?? [])].sort(
                (left, right) =>
                    left.pick_sequence - right.pick_sequence ||
                    left.id - right.id,
            ),
        [wave?.tasks],
    );
    const currentTask = tasks.find((task) => task.status === 'pending') ?? null;
    const doneCount = tasks.filter((task) => task.status !== 'pending').length;

    const pendingAllocations = useMemo(
        () =>
            tasks.flatMap((task) =>
                (task.allocations ?? []).filter(
                    (allocation) => allocation.status === 'pending',
                ),
            ),
        [tasks],
    );

    useEffect(() => {
        if (currentTask) {
            setPickedQty(currentTask.requested_qty);
        }
    }, [currentTask]);

    const invalidate = () => {
        void queryClient.invalidateQueries({
            queryKey: ['wms-pick-wave', waveUlid],
        });
        void queryClient.invalidateQueries({ queryKey: ['wms-pick-waves'] });
    };

    const confirmPick = useMutation({
        mutationFn: async () => {
            if (!currentTask) {
                return;
            }

            const verification = verifyPickScan(currentTask, {
                binCode,
                productCode,
                lotNumber,
            });

            if (!verification.ok) {
                const key =
                    verification.error === 'bin'
                        ? 'page.wms_scanner.error_bin'
                        : verification.error === 'product'
                          ? 'page.wms_scanner.error_product'
                          : 'page.wms_scanner.error_lot';

                throw new Error(t(key));
            }

            await axios.post(
                `/api/warehouse-pick-waves/${waveUlid}/tasks/${currentTask.ulid}/confirm-pick`,
                {
                    picked_qty: pickedQty,
                    bin_code: binCode === '' ? null : binCode,
                    product_code: productCode === '' ? null : productCode,
                    lot_number: lotNumber === '' ? null : lotNumber,
                },
            );
        },
        onSuccess: () => {
            toast.success(t('page.wms_scanner.pick_confirmed'));
            setBinCode('');
            setProductCode('');
            setLotNumber('');
            invalidate();
        },
        onError: (error) => {
            if (isAxiosError(error)) {
                toast.error(parseApiError(error).message);

                return;
            }

            toast.error(
                error instanceof Error ? error.message : t('common.error'),
            );
        },
    });

    const confirmSortation = useMutation({
        mutationFn: async () => {
            await axios.post(
                `/api/warehouse-pick-waves/${waveUlid}/confirm-sortation`,
                {
                    allocations: pendingAllocations.map((allocation) => ({
                        ulid: allocation.ulid,
                    })),
                },
            );
        },
        onSuccess: () => {
            toast.success(t('page.wms_scanner.sortation_confirmed'));
            invalidate();
        },
        onError: (error) => toast.error(parseApiError(error).message),
    });

    const progress =
        tasks.length === 0 ? 0 : Math.round((doneCount / tasks.length) * 100);

    return (
        <AppLayout>
            <Helmet>
                <title>
                    {wave
                        ? `${t('page.wms_scanner.title')} — ${wave.wave_number}`
                        : t('page.wms_scanner.title')}
                </title>
            </Helmet>

            <div className="mx-auto w-full max-w-lg space-y-4 p-4 pb-28">
                <div className="flex items-center justify-between gap-2">
                    <Button
                        variant="secondary"
                        size="sm"
                        onClick={() => navigate('/wms/pick-waves')}
                    >
                        <ArrowLeft className="size-3.5" />
                        {t('common.back')}
                    </Button>
                    {wave && (
                        <Badge variant="info">
                            {t(`page.wms_pick_waves.status_${wave.status}`)}
                        </Badge>
                    )}
                </div>

                {wave && (
                    <div className="space-y-2">
                        <h1 className="text-xl font-semibold">
                            {wave.wave_number}
                        </h1>
                        <p className="text-sm text-muted-foreground">
                            {wave.warehouse?.name ?? '—'} ·{' '}
                            {t(`page.wms_pick_waves.mode_${wave.picking_mode}`)}
                        </p>
                        <Progress value={progress} />
                        <p className="text-xs text-muted-foreground">
                            {t('page.wms_scanner.progress', {
                                done: String(doneCount),
                                total: String(tasks.length),
                            })}
                        </p>
                    </div>
                )}

                {currentTask ? (
                    <Card>
                        <CardHeader>
                            <CardTitle className="flex items-center gap-2 text-base">
                                <ScanBarcode className="size-4" />
                                {t('page.wms_scanner.current_pick')}
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-4">
                            <div className="grid grid-cols-2 gap-3 text-sm">
                                <div>
                                    <div className="text-muted-foreground">
                                        {t('page.wms_scanner.bin')}
                                    </div>
                                    <div className="text-lg font-semibold">
                                        {currentTask.source_bin?.code ?? '—'}
                                    </div>
                                </div>
                                <div>
                                    <div className="text-muted-foreground">
                                        {t('page.wms_scanner.quantity')}
                                    </div>
                                    <div className="text-lg font-semibold tabular-nums">
                                        {currentTask.requested_qty}
                                    </div>
                                </div>
                                <div>
                                    <div className="text-muted-foreground">
                                        {t('page.wms_scanner.product')}
                                    </div>
                                    <div className="font-medium">
                                        {currentTask.product?.name ?? '—'}
                                    </div>
                                    <div className="text-xs text-muted-foreground">
                                        {currentTask.product?.code ?? ''}
                                    </div>
                                </div>
                                <div>
                                    <div className="text-muted-foreground">
                                        {t('page.wms_scanner.lot')}
                                    </div>
                                    <div className="font-medium">
                                        {currentTask.lot?.lot_number ?? '—'}
                                    </div>
                                </div>
                            </div>

                            <div className="space-y-1.5">
                                <Label htmlFor="scan-bin">
                                    {t('page.wms_scanner.scan_bin')}
                                </Label>
                                <Input
                                    id="scan-bin"
                                    className="h-11 text-base"
                                    autoFocus
                                    value={binCode}
                                    onChange={(event) =>
                                        setBinCode(event.target.value)
                                    }
                                    placeholder={
                                        currentTask.source_bin?.barcode ??
                                        currentTask.source_bin?.code ??
                                        ''
                                    }
                                />
                            </div>

                            <div className="space-y-1.5">
                                <Label htmlFor="scan-product">
                                    {t('page.wms_scanner.scan_product')}
                                </Label>
                                <Input
                                    id="scan-product"
                                    className="h-11 text-base"
                                    value={productCode}
                                    onChange={(event) =>
                                        setProductCode(event.target.value)
                                    }
                                    placeholder={
                                        currentTask.product?.code ?? ''
                                    }
                                />
                            </div>

                            {currentTask.lot && (
                                <div className="space-y-1.5">
                                    <Label htmlFor="scan-lot">
                                        {t('page.wms_scanner.scan_lot')}
                                    </Label>
                                    <Input
                                        id="scan-lot"
                                        className="h-11 text-base"
                                        value={lotNumber}
                                        onChange={(event) =>
                                            setLotNumber(event.target.value)
                                        }
                                        placeholder={
                                            currentTask.lot?.lot_number ?? ''
                                        }
                                    />
                                </div>
                            )}

                            <div className="space-y-1.5">
                                <Label htmlFor="scan-qty">
                                    {t('page.wms_scanner.picked_qty')}
                                </Label>
                                <Input
                                    id="scan-qty"
                                    className="h-11 text-base tabular-nums"
                                    inputMode="decimal"
                                    value={pickedQty}
                                    onChange={(event) =>
                                        setPickedQty(event.target.value)
                                    }
                                />
                                <p className="text-xs text-muted-foreground">
                                    {t('page.wms_scanner.short_pick_hint')}
                                </p>
                            </div>
                        </CardContent>
                    </Card>
                ) : (
                    <Card>
                        <CardContent className="flex flex-col items-center gap-2 py-8 text-center">
                            <CheckCircle2 className="size-8 text-success" />
                            <p className="font-medium">
                                {t('page.wms_scanner.all_picked')}
                            </p>
                        </CardContent>
                    </Card>
                )}

                {pendingAllocations.length > 0 && (
                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">
                                {t('page.wms_scanner.sortation_title')}
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-3">
                            <p className="text-sm text-muted-foreground">
                                {t('page.wms_scanner.sortation_hint', {
                                    count: String(pendingAllocations.length),
                                })}
                            </p>
                            <div className="space-y-1 text-sm">
                                {pendingAllocations.map((allocation) => (
                                    <div
                                        key={allocation.ulid}
                                        className="flex items-center justify-between rounded-md bg-secondary/50 px-3 py-2"
                                    >
                                        <span className="font-medium">
                                            {allocation.delivery_order
                                                ?.delivery_number ?? '—'}
                                        </span>
                                        <span className="tabular-nums">
                                            {allocation.allocated_qty} →{' '}
                                            {allocation.target_staging_bin
                                                ?.code ?? '—'}
                                        </span>
                                    </div>
                                ))}
                            </div>
                            <Button
                                className="w-full"
                                disabled={
                                    !can(
                                        'warehouse_pick_wave.confirm_sortation',
                                    ) || confirmSortation.isPending
                                }
                                onClick={() => confirmSortation.mutate()}
                            >
                                {t('page.wms_scanner.confirm_sortation')}
                            </Button>
                        </CardContent>
                    </Card>
                )}
            </div>

            {currentTask && (
                <div className="fixed inset-x-0 bottom-0 border-t border-border bg-background p-4 pb-[max(1rem,env(safe-area-inset-bottom))]">
                    <div className="mx-auto max-w-lg">
                        <Button
                            className="h-12 w-full text-base"
                            disabled={
                                !can('warehouse_pick_wave.confirm_pick') ||
                                confirmPick.isPending
                            }
                            onClick={() => confirmPick.mutate()}
                        >
                            <ScanBarcode className="size-4" />
                            {confirmPick.isPending
                                ? t('common.saving')
                                : t('page.wms_scanner.confirm_pick')}
                        </Button>
                    </div>
                </div>
            )}
        </AppLayout>
    );
}
