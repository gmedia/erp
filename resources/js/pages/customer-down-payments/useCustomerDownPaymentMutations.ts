'use client';

import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import {
    CUSTOMER_DOWN_PAYMENT_ENDPOINT,
    CUSTOMER_DOWN_PAYMENT_QUERY_KEY,
} from './customer-down-payments-helpers';

export function useCustomerDownPaymentMutations() {
    const { t } = useTranslation();
    const queryClient = useQueryClient();

    const invalidateRelated = () => {
        void queryClient.invalidateQueries({
            queryKey: ['customer-invoices'],
        });
        void queryClient.invalidateQueries({
            queryKey: ['finance-eligible-documents'],
        });
        void queryClient.invalidateQueries({
            queryKey: ['ar-aging-report'],
        });
        void queryClient.invalidateQueries({
            queryKey: ['ar-outstanding-report'],
        });
        void queryClient.invalidateQueries({
            queryKey: ['customer-statement-report'],
        });
        void queryClient.invalidateQueries({
            queryKey: ['aging-dashboard'],
        });
    };

    const invalidate = () => {
        void queryClient.invalidateQueries({
            queryKey: CUSTOMER_DOWN_PAYMENT_QUERY_KEY,
        });
        invalidateRelated();
    };

    const saveMutation = useMutation({
        mutationFn: async ({
            ulid,
            payload,
        }: {
            ulid?: string;
            payload: Record<string, unknown>;
        }) => {
            const response = ulid
                ? await axios.put(
                      `${CUSTOMER_DOWN_PAYMENT_ENDPOINT}/${ulid}`,
                      payload,
                  )
                : await axios.post(CUSTOMER_DOWN_PAYMENT_ENDPOINT, payload);

            return response.data;
        },
        onSuccess: (_data, variables) => {
            invalidate();
            toast.success(
                t(
                    variables.ulid
                        ? 'page.customer_down_payments.toast.updated'
                        : 'page.customer_down_payments.toast.created',
                ),
            );
        },
    });

    const confirmMutation = useMutation({
        mutationFn: async ({ ulid }: { ulid: string }) => {
            const response = await axios.post(
                `${CUSTOMER_DOWN_PAYMENT_ENDPOINT}/${ulid}/confirm`,
            );

            return response.data;
        },
        onSuccess: () => {
            invalidate();
            toast.success(t('page.customer_down_payments.toast.confirmed'));
        },
    });

    const deleteMutation = useMutation({
        mutationFn: async ({ ulid }: { ulid: string }) => {
            await axios.delete(`${CUSTOMER_DOWN_PAYMENT_ENDPOINT}/${ulid}`);
        },
        onSuccess: (_data, { ulid }) => {
            queryClient.removeQueries({
                queryKey: [...CUSTOMER_DOWN_PAYMENT_QUERY_KEY, 'detail', ulid],
            });
            void queryClient.invalidateQueries({
                queryKey: [...CUSTOMER_DOWN_PAYMENT_QUERY_KEY, 'list'],
            });
            invalidateRelated();
            toast.success(t('page.customer_down_payments.toast.deleted'));
        },
    });

    const applyMutation = useMutation({
        mutationFn: async ({
            ulid,
            payload,
        }: {
            ulid: string;
            payload: Record<string, unknown>;
        }) => {
            const response = await axios.post(
                `${CUSTOMER_DOWN_PAYMENT_ENDPOINT}/${ulid}/allocations`,
                payload,
            );

            return response.data;
        },
        onSuccess: () => {
            invalidate();
            toast.success(t('page.customer_down_payments.toast.applied'));
        },
    });

    const voidMutation = useMutation({
        mutationFn: async ({
            ulid,
            payload,
        }: {
            ulid: string;
            payload: Record<string, unknown>;
        }) => {
            const response = await axios.post(
                `${CUSTOMER_DOWN_PAYMENT_ENDPOINT}/${ulid}/void`,
                payload,
            );

            return response.data;
        },
        onSuccess: () => {
            invalidate();
            toast.success(t('page.customer_down_payments.toast.voided'));
        },
    });

    const reverseMutation = useMutation({
        mutationFn: async ({
            ulid,
            allocationUlid,
            payload,
        }: {
            ulid: string;
            allocationUlid: string;
            payload: Record<string, unknown>;
        }) => {
            const response = await axios.post(
                `${CUSTOMER_DOWN_PAYMENT_ENDPOINT}/${ulid}/allocations/${allocationUlid}/reverse`,
                payload,
            );

            return response.data;
        },
        onSuccess: () => {
            invalidate();
            toast.success(t('page.customer_down_payments.toast.reversed'));
        },
    });

    return {
        saveMutation,
        confirmMutation,
        deleteMutation,
        applyMutation,
        voidMutation,
        reverseMutation,
    };
}
