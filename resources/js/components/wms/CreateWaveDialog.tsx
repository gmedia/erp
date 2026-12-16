'use client';

import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { ScrollArea } from '@/components/ui/scroll-area';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Skeleton } from '@/components/ui/skeleton';
import type {
    EligibleDeliveryOrder,
    PaginatedResponse,
    WarehouseOption,
    WmsBin,
} from '@/components/wms/wms-types';
import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { parseApiError } from '@/utils/errorHandling';
import { formatDate } from '@/utils/formatters';

export function CreateWaveDialog({
    warehouses,
    isSaving,
    onClose,
    onSubmit,
}: Readonly<{
    warehouses: WarehouseOption[];
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (payload: {
        warehouse_id: number;
        picking_mode: string;
        staging_bin_id: number | null;
        delivery_order_ids: number[];
    }) => void;
}>) {
    const { t } = useTranslation();
    const queryClient = useQueryClient();
    const [warehouseId, setWarehouseId] = useState('');
    const [pickingMode, setPickingMode] = useState('wave');
    const [stagingBinId, setStagingBinId] = useState('');
    const [selectedOrders, setSelectedOrders] = useState<number[]>([]);

    const binsQuery = useQuery({
        queryKey: ['wms-pick-waves', 'bins', warehouseId],
        queryFn: async () => {
            const { data } = await axios.get<PaginatedResponse<WmsBin>>(
                '/api/warehouse-bins',
                {
                    params: {
                        warehouse_id: Number(warehouseId),
                        is_active: 1,
                        per_page: 200,
                    },
                },
            );

            return data.data;
        },
        enabled: warehouseId !== '',
    });

    const ordersQuery = useQuery({
        queryKey: ['wms-pick-waves', 'eligible-orders', warehouseId],
        queryFn: async () => {
            const { data } = await axios.get<{
                data: EligibleDeliveryOrder[];
            }>('/api/warehouse-pick-waves/eligible-delivery-orders', {
                params: { warehouse_id: Number(warehouseId) },
            });

            return data.data;
        },
        enabled: warehouseId !== '',
    });

    const toggleOrder = (orderId: number) => {
        setSelectedOrders((previous) =>
            previous.includes(orderId)
                ? previous.filter((id) => id !== orderId)
                : [...previous, orderId],
        );
    };

    const canSubmit =
        warehouseId !== '' &&
        selectedOrders.length > 0 &&
        (pickingMode === 'wave' || stagingBinId !== '');

    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open) {
                    onClose();
                }
            }}
        >
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>
                        {t('page.wms_pick_waves.create_title')}
                    </DialogTitle>
                    <DialogDescription>
                        {t('page.wms_pick_waves.create_description')}
                    </DialogDescription>
                </DialogHeader>

                {(binsQuery.isError || ordersQuery.isError) && (
                    <Alert variant="destructive">
                        <AlertTitle>
                            {t('page.wms_pick_waves.load_error')}
                        </AlertTitle>
                        <AlertDescription className="flex items-center justify-between gap-2">
                            <span>
                                {
                                    parseApiError(
                                        binsQuery.error ?? ordersQuery.error,
                                    ).message
                                }
                            </span>
                            <Button
                                size="sm"
                                variant="secondary"
                                onClick={() => {
                                    void queryClient.invalidateQueries({
                                        queryKey: ['wms-pick-waves'],
                                    });
                                }}
                            >
                                {t('page.wms_pick_waves.retry')}
                            </Button>
                        </AlertDescription>
                    </Alert>
                )}

                <form
                    className="space-y-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        if (!canSubmit) {
                            return;
                        }
                        onSubmit({
                            warehouse_id: Number(warehouseId),
                            picking_mode: pickingMode,
                            staging_bin_id:
                                stagingBinId === ''
                                    ? null
                                    : Number(stagingBinId),
                            delivery_order_ids: selectedOrders,
                        });
                    }}
                >
                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="space-y-1.5">
                            <Label htmlFor="wave-warehouse">
                                {t('page.wms_pick_waves.warehouse')}
                            </Label>
                            <Select
                                value={warehouseId}
                                onValueChange={(value) => {
                                    setWarehouseId(value);
                                    setStagingBinId('');
                                    setSelectedOrders([]);
                                }}
                            >
                                <SelectTrigger id="wave-warehouse">
                                    <SelectValue
                                        placeholder={t(
                                            'page.wms_locations.select_warehouse',
                                        )}
                                    />
                                </SelectTrigger>
                                <SelectContent>
                                    {warehouses.map((warehouse) => (
                                        <SelectItem
                                            key={warehouse.id}
                                            value={String(warehouse.id)}
                                        >
                                            {warehouse.code
                                                ? `${warehouse.code} — ${warehouse.name}`
                                                : warehouse.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>

                        <div className="space-y-1.5">
                            <Label htmlFor="wave-mode">
                                {t('page.wms_pick_waves.picking_mode')}
                            </Label>
                            <Select
                                value={pickingMode}
                                onValueChange={setPickingMode}
                            >
                                <SelectTrigger id="wave-mode">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="wave">
                                        {t('page.wms_pick_waves.mode_wave')}
                                    </SelectItem>
                                    <SelectItem value="batch">
                                        {t('page.wms_pick_waves.mode_batch')}
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                        </div>

                        <div className="space-y-1.5 sm:col-span-2">
                            <Label htmlFor="wave-staging">
                                {t('page.wms_pick_waves.staging_bin')}
                            </Label>
                            <Select
                                value={stagingBinId}
                                onValueChange={setStagingBinId}
                                disabled={binsQuery.isLoading}
                            >
                                <SelectTrigger id="wave-staging">
                                    <SelectValue
                                        placeholder={t(
                                            'page.wms_pick_waves.select_staging_bin',
                                        )}
                                    />
                                </SelectTrigger>
                                <SelectContent>
                                    {binsQuery.isLoading && (
                                        <div className="space-y-2 p-2">
                                            <Skeleton className="h-4 w-full" />
                                            <Skeleton className="h-4 w-3/4" />
                                        </div>
                                    )}
                                    {!binsQuery.isLoading &&
                                        (binsQuery.data ?? []).length === 0 && (
                                            <p className="p-2 text-xs text-muted-foreground">
                                                {t(
                                                    'page.wms_pick_waves.no_active_bins',
                                                )}
                                            </p>
                                        )}
                                    {(binsQuery.data ?? []).map((bin) => (
                                        <SelectItem
                                            key={bin.id}
                                            value={String(bin.id)}
                                        >
                                            {bin.code} —{' '}
                                            {t(
                                                `page.wms_locations.bin_type_${bin.bin_type}`,
                                            )}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            {pickingMode === 'batch' && (
                                <p className="text-xs text-muted-foreground">
                                    {t(
                                        'page.wms_pick_waves.staging_bin_required_hint',
                                    )}
                                </p>
                            )}
                        </div>
                    </div>

                    <div className="space-y-2">
                        <div className="flex items-center justify-between">
                            <Label>
                                {t('page.wms_pick_waves.delivery_orders')}
                            </Label>
                            <span className="text-xs text-muted-foreground">
                                {t('page.wms_pick_waves.selected_count', {
                                    count: String(selectedOrders.length),
                                })}
                            </span>
                        </div>

                        <ScrollArea className="h-64 rounded-lg bg-secondary/40 p-2">
                            {ordersQuery.isLoading ? (
                                <p className="p-3 text-sm text-muted-foreground">
                                    {t('common.loading')}
                                </p>
                            ) : (ordersQuery.data ?? []).length === 0 ? (
                                <p className="p-3 text-sm text-muted-foreground">
                                    {t(
                                        'page.wms_pick_waves.no_eligible_orders',
                                    )}
                                </p>
                            ) : (
                                <div className="space-y-1">
                                    {(ordersQuery.data ?? []).map((order) => (
                                        <label
                                            key={order.id}
                                            className="flex cursor-pointer items-center gap-3 rounded-md p-2 hover:bg-accent"
                                        >
                                            <Checkbox
                                                checked={selectedOrders.includes(
                                                    order.id,
                                                )}
                                                onCheckedChange={() =>
                                                    toggleOrder(order.id)
                                                }
                                            />
                                            <span className="min-w-0 flex-1">
                                                <span className="block truncate text-sm font-medium">
                                                    {order.delivery_number}
                                                </span>
                                                <span className="block truncate text-xs text-muted-foreground">
                                                    {order.customer_name ?? '—'}{' '}
                                                    ·{' '}
                                                    {formatDate(
                                                        order.delivery_date,
                                                        { fallback: '—' },
                                                    )}{' '}
                                                    ·{' '}
                                                    {t(
                                                        'page.wms_pick_waves.item_count',
                                                        {
                                                            count: String(
                                                                order.item_count,
                                                            ),
                                                        },
                                                    )}
                                                </span>
                                            </span>
                                        </label>
                                    ))}
                                </div>
                            )}
                        </ScrollArea>
                    </div>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="secondary"
                            onClick={onClose}
                        >
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" disabled={!canSubmit || isSaving}>
                            {isSaving ? t('common.saving') : t('common.create')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
