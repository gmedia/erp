'use client';

import { useTranslation } from '@/contexts/i18n-context';
import axiosInstance from '@/lib/axios';
import type { ProductionOrderItem } from '@/types/manufacturing-production-order';
import { handleApiError } from '@/utils/errorHandling';
import { useQueryClient } from '@tanstack/react-query';
import { useCallback, useState } from 'react';
import { toast } from 'sonner';
import {
    PRODUCTION_ORDER_QUERY_KEY,
    productionOrderPath,
    type ProductionOrderConfirmAction,
} from './production-order-helpers';

interface ConfirmTarget {
    action: ProductionOrderConfirmAction;
    order: ProductionOrderItem;
}

/**
 * Aksi alur perintah produksi tanpa input tambahan (ajukan, rilis, batalkan) lewat konfirmasi.
 * Satu instance per halaman dibagi ke dialog detail agar konfirmasi tidak diduplikasi.
 */
export function useProductionOrderActions() {
    const { t } = useTranslation();
    const queryClient = useQueryClient();
    const [target, setTarget] = useState<ConfirmTarget | null>(null);
    const [busy, setBusy] = useState(false);

    const request = useCallback(
        (action: ProductionOrderConfirmAction, order: ProductionOrderItem) =>
            setTarget({ action, order }),
        [],
    );
    const clear = useCallback(() => setTarget(null), []);

    const confirm = useCallback(async (): Promise<boolean> => {
        if (!target) {
            return false;
        }
        setBusy(true);
        try {
            await axiosInstance.post(
                productionOrderPath(target.order, target.action),
            );
            await queryClient.invalidateQueries({
                queryKey: PRODUCTION_ORDER_QUERY_KEY,
            });
            toast.success(
                t(`page.production_orders.toast.${target.action}_success`),
            );
            setTarget(null);
            return true;
        } catch (error: unknown) {
            handleApiError(
                error,
                t(`page.production_orders.toast.${target.action}_failed`),
            );
            return false;
        } finally {
            setBusy(false);
        }
    }, [queryClient, t, target]);

    return { target, busy, request, clear, confirm };
}

export type ProductionOrderActions = ReturnType<
    typeof useProductionOrderActions
>;
