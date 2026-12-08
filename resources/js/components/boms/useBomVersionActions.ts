'use client';

import { useTranslation } from '@/contexts/i18n-context';
import axiosInstance from '@/lib/axios';
import type { BomItem, BomVersionItem } from '@/types/manufacturing-bom';
import { handleApiError } from '@/utils/errorHandling';
import { useQueryClient } from '@tanstack/react-query';
import { useCallback, useState } from 'react';
import { toast } from 'sonner';
import {
    BOM_QUERY_KEY,
    bomVersionPath,
    type BomVersionAction,
} from './bom-helpers';

export type BomConfirmAction = Exclude<BomVersionAction, 'clone'>;

interface BomVersionTarget {
    action: BomConfirmAction;
    bom: BomItem;
    version: BomVersionItem;
}

/**
 * Aksi versi BOM (klon langsung; aktifkan/arsipkan lewat konfirmasi). Satu instance per halaman
 * dibagi ke menu baris dan dialog penguraian komponen agar konfirmasi tidak diduplikasi.
 */
export function useBomVersionActions() {
    const { t } = useTranslation();
    const queryClient = useQueryClient();
    const [target, setTarget] = useState<BomVersionTarget | null>(null);
    const [busy, setBusy] = useState(false);

    const run = useCallback(
        async (
            action: BomVersionAction,
            bom: BomItem,
            version: BomVersionItem,
        ): Promise<boolean> => {
            setBusy(true);
            try {
                await axiosInstance.post(bomVersionPath(bom, version, action));
                await queryClient.invalidateQueries({
                    queryKey: BOM_QUERY_KEY,
                });
                toast.success(t(`page.boms.toast.${action}_success`));
                setTarget(null);
                return true;
            } catch (error: unknown) {
                handleApiError(error, t(`page.boms.toast.${action}_failed`));
                return false;
            } finally {
                setBusy(false);
            }
        },
        [queryClient, t],
    );

    const request = useCallback(
        (action: BomConfirmAction, bom: BomItem, version: BomVersionItem) =>
            setTarget({ action, bom, version }),
        [],
    );

    const clear = useCallback(() => setTarget(null), []);

    const confirm = useCallback(() => {
        if (!target) {
            return Promise.resolve(false);
        }

        return run(target.action, target.bom, target.version);
    }, [run, target]);

    return { target, busy, run, request, clear, confirm };
}

export type BomVersionActions = ReturnType<typeof useBomVersionActions>;
