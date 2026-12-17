'use client';

import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { handleApiError } from '@/utils/errorHandling';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import { KONTRABON_ENDPOINT, KONTRABON_QUERY_KEY } from './kontrabon-helpers';

type KontrabonAction = 'acknowledge' | 'complete' | 'cancel';

interface KontrabonActionVariables {
    ulid: string;
    payload?: Record<string, unknown>;
}

// Segmen kunci terjemahan toast: `page.kontrabon.<segmen>.success|failed`.
const ACTION_TOAST_KEY: Record<KontrabonAction, string> = {
    acknowledge: 'ack',
    complete: 'complete',
    cancel: 'cancel',
};

function useKontrabonAction(action: KontrabonAction) {
    const { t } = useTranslation();
    const queryClient = useQueryClient();
    const toastKey = ACTION_TOAST_KEY[action];

    return useMutation({
        mutationFn: async ({ ulid, payload }: KontrabonActionVariables) => {
            const response = await axios.post(
                `${KONTRABON_ENDPOINT}/${ulid}/${action}`,
                payload,
            );

            return response.data;
        },
        onSuccess: () => {
            void queryClient.invalidateQueries({
                queryKey: KONTRABON_QUERY_KEY,
            });
            toast.success(t(`page.kontrabon.${toastKey}.success`));
        },
        onError: (error) => {
            handleApiError(error, t(`page.kontrabon.${toastKey}.failed`));
        },
    });
}

export function useKontrabonMutations() {
    const { t } = useTranslation();
    const queryClient = useQueryClient();

    const createMutation = useMutation({
        mutationFn: async (payload: Record<string, unknown>) => {
            const response = await axios.post(KONTRABON_ENDPOINT, payload);

            return response.data;
        },
        onSuccess: () => {
            void queryClient.invalidateQueries({
                queryKey: KONTRABON_QUERY_KEY,
            });
            toast.success(t('page.kontrabon.toast.created'));
        },
        onError: (error) => {
            handleApiError(error, t('page.kontrabon.toast.create_failed'));
        },
    });
    const acknowledgeMutation = useKontrabonAction('acknowledge');
    const completeMutation = useKontrabonAction('complete');
    const cancelMutation = useKontrabonAction('cancel');

    return {
        createMutation,
        acknowledgeMutation,
        completeMutation,
        cancelMutation,
    };
}
