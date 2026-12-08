'use client';

import { useTranslation } from '@/contexts/i18n-context';
import axiosInstance from '@/lib/axios';
import { handleApiError } from '@/utils/errorHandling';
import { useQueryClient } from '@tanstack/react-query';
import { useCallback, useState } from 'react';
import { toast } from 'sonner';
import {
    INTERCOMPANY_TX_ENDPOINT,
    INTERCOMPANY_TX_QUERY_KEY,
    type IntercompanyTransactionItem,
    type IntercompanyWorkflowAction,
} from './intercompany-helpers';

type WorkflowTarget = {
    action: IntercompanyWorkflowAction;
    item: IntercompanyTransactionItem;
};

/**
 * 403 pada alur ini membawa penjelasan bisnis dari server (SoD: pengaju/pembuat tidak boleh
 * menyetujui sendiri). `handleApiError` menggantinya dengan pesan izin generik, sehingga pesan
 * server ditampilkan langsung agar pengguna tahu alasan penolakan.
 */
function reportWorkflowError(error: unknown, fallback: string): void {
    const response = (
        error as { response?: { status?: number; data?: { message?: string } } }
    ).response;

    if (response?.status === 403 && response.data?.message) {
        toast.error(response.data.message);
        return;
    }

    handleApiError(error, fallback);
}

/**
 * Aksi workflow transaksi antar perusahaan (submit/approve/post/cancel/reverse). Satu instance
 * per tab dibagi ke tabel dan dialog agar konfirmasi `StatusActionDialog` tidak diduplikasi.
 * Pesan SoD dari server (403 `approval.self_approval_forbidden`) ditampilkan apa adanya.
 */
export function useIntercompanyWorkflow() {
    const { t } = useTranslation();
    const queryClient = useQueryClient();
    const [target, setTarget] = useState<WorkflowTarget | null>(null);
    const [busy, setBusy] = useState(false);

    const run = useCallback(
        async (
            action: IntercompanyWorkflowAction | 'reverse',
            item: IntercompanyTransactionItem,
            body?: Record<string, unknown>,
        ) => {
            setBusy(true);
            try {
                await axiosInstance.post(
                    `${INTERCOMPANY_TX_ENDPOINT}/${item.ulid}/${action}`,
                    body,
                );
                await queryClient.invalidateQueries({
                    queryKey: INTERCOMPANY_TX_QUERY_KEY,
                });
                await queryClient.invalidateQueries({
                    queryKey: ['intercompany-reconciliation'],
                });
                setTarget(null);
                return true;
            } catch (error: unknown) {
                reportWorkflowError(
                    error,
                    t(`page.intercompany.action_failed.${action}`),
                );
                return false;
            } finally {
                setBusy(false);
            }
        },
        [queryClient, t],
    );

    const request = useCallback(
        (
            action: IntercompanyWorkflowAction,
            item: IntercompanyTransactionItem,
        ) => setTarget({ action, item }),
        [],
    );

    const clear = useCallback(() => setTarget(null), []);

    const confirm = useCallback(() => {
        if (!target) {
            return Promise.resolve(false);
        }
        return run(target.action, target.item);
    }, [run, target]);

    return { target, busy, request, clear, confirm, run };
}

export type IntercompanyWorkflow = ReturnType<typeof useIntercompanyWorkflow>;
