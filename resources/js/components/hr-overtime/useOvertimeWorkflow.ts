'use client';

import { useTranslation } from '@/contexts/i18n-context';
import axiosInstance from '@/lib/axios';
import { handleApiError } from '@/utils/errorHandling';
import { useQueryClient } from '@tanstack/react-query';
import { useCallback, useState } from 'react';
import type { OvertimeRequestItem } from './hr-overtime-helpers';

export const OVERTIME_API_ENDPOINT = '/api/overtime-requests';
export const OVERTIME_QUERY_KEY = ['overtime-requests'];

export type OvertimeWorkflowAction = 'submit' | 'approve' | 'reject' | 'cancel';

type OvertimeWorkflowTarget = {
    action: OvertimeWorkflowAction;
    item: OvertimeRequestItem;
};

/**
 * Aksi workflow pengajuan lembur (submit/approve/reject/cancel). Satu instance per tab
 * dibagi ke tabel dan dialog detail agar konfirmasi `StatusActionDialog` tidak diduplikasi.
 */
export function useOvertimeWorkflow() {
    const { t } = useTranslation();
    const queryClient = useQueryClient();
    const [target, setTarget] = useState<OvertimeWorkflowTarget | null>(null);
    const [busy, setBusy] = useState(false);

    const run = useCallback(
        async (
            action: OvertimeWorkflowAction,
            item: OvertimeRequestItem,
            body?: Record<string, unknown>,
        ) => {
            setBusy(true);
            try {
                await axiosInstance.post(
                    `${OVERTIME_API_ENDPOINT}/${item.ulid}/${action}`,
                    body,
                );
                await queryClient.invalidateQueries({
                    queryKey: OVERTIME_QUERY_KEY,
                });
                setTarget(null);
                return true;
            } catch (error: unknown) {
                handleApiError(
                    error,
                    t(`page.hr_overtime.action_failed.${action}`),
                );
                return false;
            } finally {
                setBusy(false);
            }
        },
        [queryClient, t],
    );

    const request = useCallback(
        (action: OvertimeWorkflowAction, item: OvertimeRequestItem) =>
            setTarget({ action, item }),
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
