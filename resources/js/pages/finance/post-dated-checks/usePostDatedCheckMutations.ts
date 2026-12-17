'use client';

import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { handleApiError } from '@/utils/errorHandling';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import {
    POST_DATED_CHECK_ENDPOINT,
    POST_DATED_CHECK_QUERY_KEY,
} from './post-dated-checks-helpers';

export function usePostDatedCheckMutations() {
    const { t } = useTranslation();
    const queryClient = useQueryClient();

    const invalidate = () => {
        void queryClient.invalidateQueries({
            queryKey: POST_DATED_CHECK_QUERY_KEY,
        });
    };

    const createMutation = useMutation({
        mutationFn: async (payload: Record<string, unknown>) => {
            const response = await axios.post(
                POST_DATED_CHECK_ENDPOINT,
                payload,
            );

            return response.data;
        },
        onSuccess: () => {
            invalidate();
            toast.success(t('page.post_dated_checks.toast.created'));
        },
        onError: (error) => {
            handleApiError(
                error,
                t('page.post_dated_checks.toast.create_failed'),
            );
        },
    });

    const actionMutation = useMutation({
        mutationFn: async ({
            ulid,
            action,
            payload,
        }: {
            ulid: string;
            action: 'deposit' | 'clear' | 'bounce';
            payload: Record<string, unknown>;
        }) => {
            const response = await axios.post(
                `${POST_DATED_CHECK_ENDPOINT}/${ulid}/${action}`,
                payload,
            );

            return response.data;
        },
        onSuccess: (_data, variables) => {
            invalidate();
            toast.success(
                t(`page.post_dated_checks.${variables.action}.success`),
            );
        },
        onError: (error, variables) => {
            handleApiError(
                error,
                t(`page.post_dated_checks.${variables.action}.failed`),
            );
        },
    });

    return { createMutation, actionMutation };
}
