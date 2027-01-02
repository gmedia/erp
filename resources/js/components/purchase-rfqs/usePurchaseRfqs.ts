'use client';

import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { handleApiError } from '@/utils/errorHandling';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import type {
    PurchaseRfq,
    PurchaseRfqAwardPayload,
    PurchaseRfqComparison,
    PurchaseRfqPayload,
    PurchaseRfqQuotePayload,
} from './types';

export const PURCHASE_RFQ_ENDPOINT = '/api/purchase-rfqs';
export const PURCHASE_RFQ_QUERY_KEY = ['purchase-rfqs'] as const;

export function usePurchaseRfqDetail(ulid: string | undefined) {
    return useQuery<PurchaseRfq>({
        queryKey: [...PURCHASE_RFQ_QUERY_KEY, 'detail', ulid],
        enabled: ulid !== undefined && ulid !== '',
        queryFn: async () => {
            const response = await axios.get<{ data: PurchaseRfq }>(
                `${PURCHASE_RFQ_ENDPOINT}/${ulid}`,
            );

            return response.data.data;
        },
    });
}

export function usePurchaseRfqComparison(ulid: string | undefined) {
    return useQuery<PurchaseRfqComparison>({
        queryKey: [...PURCHASE_RFQ_QUERY_KEY, 'comparison', ulid],
        enabled: ulid !== undefined && ulid !== '',
        queryFn: async () => {
            const response = await axios.get<{ data: PurchaseRfqComparison }>(
                `${PURCHASE_RFQ_ENDPOINT}/${ulid}/comparison`,
            );

            return response.data.data;
        },
    });
}

export function usePurchaseRfqMutations() {
    const { t } = useTranslation();
    const queryClient = useQueryClient();
    const invalidate = () =>
        queryClient.invalidateQueries({ queryKey: PURCHASE_RFQ_QUERY_KEY });
    const onError = (error: unknown) =>
        handleApiError(error, t('purchase_rfq.ui.toast.failed'));

    const create = useMutation({
        mutationFn: async (payload: PurchaseRfqPayload) => {
            const response = await axios.post<{ data: PurchaseRfq }>(
                PURCHASE_RFQ_ENDPOINT,
                payload,
            );

            return response.data.data;
        },
        onSuccess: async () => {
            toast.success(t('purchase_rfq.ui.toast.created'));
            await invalidate();
        },
        onError,
    });

    const update = useMutation({
        mutationFn: async ({
            ulid,
            payload,
        }: {
            ulid: string;
            payload: PurchaseRfqPayload;
        }) => {
            const response = await axios.put<{ data: PurchaseRfq }>(
                `${PURCHASE_RFQ_ENDPOINT}/${ulid}`,
                payload,
            );

            return response.data.data;
        },
        onSuccess: async () => {
            toast.success(t('purchase_rfq.ui.toast.updated'));
            await invalidate();
        },
        onError,
    });

    const remove = useMutation({
        mutationFn: (ulid: string) =>
            axios.delete(`${PURCHASE_RFQ_ENDPOINT}/${ulid}`),
        onSuccess: async () => {
            toast.success(t('purchase_rfq.ui.toast.deleted'));
            await queryClient.invalidateQueries({
                queryKey: [...PURCHASE_RFQ_QUERY_KEY, 'list'],
            });
        },
        onError,
    });

    const send = useMutation({
        mutationFn: async (ulid: string) => {
            const response = await axios.post<{ data: PurchaseRfq }>(
                `${PURCHASE_RFQ_ENDPOINT}/${ulid}/send`,
            );

            return response.data.data;
        },
        onSuccess: async () => {
            toast.success(t('purchase_rfq.ui.toast.sent'));
            await invalidate();
        },
        onError,
    });

    const recordQuote = useMutation({
        mutationFn: async ({
            ulid,
            payload,
        }: {
            ulid: string;
            payload: PurchaseRfqQuotePayload;
        }) => {
            const response = await axios.post<{ data: PurchaseRfq }>(
                `${PURCHASE_RFQ_ENDPOINT}/${ulid}/quotes`,
                payload,
            );

            return response.data.data;
        },
        onSuccess: async () => {
            await invalidate();
        },
        onError,
    });

    const award = useMutation({
        mutationFn: async ({
            ulid,
            payload,
        }: {
            ulid: string;
            payload: PurchaseRfqAwardPayload;
        }) => {
            const response = await axios.post<{ data: PurchaseRfq }>(
                `${PURCHASE_RFQ_ENDPOINT}/${ulid}/award`,
                payload,
            );

            return response.data.data;
        },
        onSuccess: async () => {
            toast.success(t('purchase_rfq.ui.toast.awarded'));
            await invalidate();
        },
        onError,
    });

    const cancel = useMutation({
        mutationFn: async ({
            ulid,
            reason,
        }: {
            ulid: string;
            reason: string;
        }) => {
            const response = await axios.post<{ data: PurchaseRfq }>(
                `${PURCHASE_RFQ_ENDPOINT}/${ulid}/cancel`,
                { reason },
            );

            return response.data.data;
        },
        onSuccess: async () => {
            toast.success(t('purchase_rfq.ui.toast.cancelled'));
            await invalidate();
        },
        onError,
    });

    return { create, update, remove, send, recordQuote, award, cancel };
}
