'use client';

import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { handleApiError } from '@/utils/errorHandling';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import { KONTRABON_ENDPOINT, KONTRABON_QUERY_KEY } from './kontrabon-helpers';

export function useKontrabonMutations() {
    const { t } = useTranslation();
    const queryClient = useQueryClient();

    const invalidate = () => {
        void queryClient.invalidateQueries({ queryKey: KONTRABON_QUERY_KEY });
    };

    const createMutation = useMutation({
        mutationFn: async (payload: Record<string, unknown>) => {
            const response = await axios.post(KONTRABON_ENDPOINT, payload);

            return response.data;
        },
        onSuccess: () => {
            invalidate();
            toast.success(t('page.kontrabon.toast.created'));
        },
        onError: (error) => {
            handleApiError(error, t('page.kontrabon.toast.create_failed'));
        },
    });

    const acknowledgeMutation = useMutation({
        mutationFn: async ({
            ulid,
            payload,
        }: {
            ulid: string;
            payload: Record<string, unknown>;
        }) => {
            const response = await axios.post(
                `${KONTRABON_ENDPOINT}/${ulid}/acknowledge`,
                payload,
            );

            return response.data;
        },
        onSuccess: () => {
            invalidate();
            toast.success(t('page.kontrabon.ack.success'));
        },
        onError: (error) => {
            handleApiError(error, t('page.kontrabon.ack.failed'));
        },
    });

    const completeMutation = useMutation({
        mutationFn: async (ulid: string) => {
            const response = await axios.post(
                `${KONTRABON_ENDPOINT}/${ulid}/complete`,
            );

            return response.data;
        },
        onSuccess: () => {
            invalidate();
            toast.success(t('page.kontrabon.complete.success'));
        },
        onError: (error) => {
            handleApiError(error, t('page.kontrabon.complete.failed'));
        },
    });

    const cancelMutation = useMutation({
        mutationFn: async (ulid: string) => {
            const response = await axios.post(
                `${KONTRABON_ENDPOINT}/${ulid}/cancel`,
            );

            return response.data;
        },
        onSuccess: () => {
            invalidate();
            toast.success(t('page.kontrabon.cancel.success'));
        },
        onError: (error) => {
            handleApiError(error, t('page.kontrabon.cancel.failed'));
        },
    });

    return {
        createMutation,
        acknowledgeMutation,
        completeMutation,
        cancelMutation,
    };
}
