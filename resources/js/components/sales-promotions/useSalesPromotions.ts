'use client';

import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { handleApiError } from '@/utils/errorHandling';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import {
    SALES_PROMOTIONS_ENDPOINT,
    SALES_PROMOTIONS_QUERY_KEY,
    type CouponPayload,
    type EvaluationPayload,
    type PromotionEvaluationResult,
    type PromotionFormPayload,
    type PromotionListResponse,
    type RedemptionListResponse,
    type RedemptionPayload,
    type SalesPromotion,
    type SalesPromotionCoupon,
    type SalesPromotionRedemption,
} from './types';

export interface PromotionListParams {
    search?: string;
    is_active?: string;
    discount_type?: string;
    applies_to?: string;
    active_on?: string;
    page: number;
    per_page: number;
}

export function useSalesPromotionsList(params: PromotionListParams) {
    return useQuery<PromotionListResponse>({
        queryKey: [...SALES_PROMOTIONS_QUERY_KEY, 'list', params],
        queryFn: async () => {
            const response = await axios.get<PromotionListResponse>(
                SALES_PROMOTIONS_ENDPOINT,
                {
                    params: {
                        page: params.page,
                        per_page: params.per_page,
                        search: params.search || undefined,
                        is_active: params.is_active || undefined,
                        discount_type: params.discount_type || undefined,
                        applies_to: params.applies_to || undefined,
                        active_on: params.active_on || undefined,
                    },
                },
            );

            return response.data;
        },
    });
}

export function useSalesPromotionDetail(ulid: string | undefined) {
    return useQuery<SalesPromotion>({
        queryKey: [...SALES_PROMOTIONS_QUERY_KEY, 'detail', ulid],
        enabled: Boolean(ulid),
        queryFn: async () => {
            const response = await axios.get<{ data: SalesPromotion }>(
                `${SALES_PROMOTIONS_ENDPOINT}/${ulid}`,
            );

            return response.data.data;
        },
    });
}

export function useSalesPromotionRedemptions(
    ulid: string | undefined,
    page: number,
) {
    return useQuery<RedemptionListResponse>({
        queryKey: [...SALES_PROMOTIONS_QUERY_KEY, 'redemptions', ulid, page],
        enabled: Boolean(ulid),
        queryFn: async () => {
            const response = await axios.get<RedemptionListResponse>(
                `${SALES_PROMOTIONS_ENDPOINT}/${ulid}/redemptions`,
                { params: { page, per_page: 10 } },
            );

            return response.data;
        },
    });
}

export function useSalesPromotionMutations() {
    const { t } = useTranslation();
    const queryClient = useQueryClient();
    const invalidateList = () =>
        queryClient.invalidateQueries({
            queryKey: [...SALES_PROMOTIONS_QUERY_KEY, 'list'],
        });
    const invalidateDetail = (ulid?: string) =>
        queryClient.invalidateQueries({
            queryKey: [...SALES_PROMOTIONS_QUERY_KEY, 'detail', ulid],
        });

    const create = useMutation({
        mutationFn: async (payload: PromotionFormPayload) => {
            const response = await axios.post<{ data: SalesPromotion }>(
                SALES_PROMOTIONS_ENDPOINT,
                payload,
            );

            return response.data.data;
        },
        onSuccess: async () => {
            toast.success(t('sales_promotions.toast.created'));
            await invalidateList();
        },
        onError: (error) =>
            handleApiError(error, t('sales_promotions.toast.failed')),
    });

    const update = useMutation({
        mutationFn: async ({
            ulid,
            payload,
        }: {
            ulid: string;
            payload: Partial<PromotionFormPayload>;
        }) => {
            const response = await axios.put<{ data: SalesPromotion }>(
                `${SALES_PROMOTIONS_ENDPOINT}/${ulid}`,
                payload,
            );

            return response.data.data;
        },
        onSuccess: async (_data, variables) => {
            toast.success(t('sales_promotions.toast.updated'));
            await Promise.all([
                invalidateList(),
                invalidateDetail(variables.ulid),
            ]);
        },
        onError: (error) =>
            handleApiError(error, t('sales_promotions.toast.failed')),
    });

    const remove = useMutation({
        mutationFn: async (ulid: string) => {
            await axios.delete(`${SALES_PROMOTIONS_ENDPOINT}/${ulid}`);
        },
        onSuccess: async () => {
            toast.success(t('sales_promotions.toast.deleted'));
            await invalidateList();
        },
        onError: (error) =>
            handleApiError(error, t('sales_promotions.toast.failed')),
    });

    const createCoupon = useMutation({
        mutationFn: async ({
            ulid,
            payload,
        }: {
            ulid: string;
            payload: CouponPayload;
        }) => {
            const response = await axios.post<{ data: SalesPromotionCoupon }>(
                `${SALES_PROMOTIONS_ENDPOINT}/${ulid}/coupons`,
                payload,
            );

            return response.data.data;
        },
        onSuccess: async (_data, variables) => {
            toast.success(t('sales_promotions.toast.coupon_created'));
            await Promise.all([
                invalidateList(),
                invalidateDetail(variables.ulid),
            ]);
        },
        onError: (error) =>
            handleApiError(error, t('sales_promotions.toast.coupon_failed')),
    });

    const updateCoupon = useMutation({
        mutationFn: async ({
            ulid,
            couponUlid,
            payload,
        }: {
            ulid: string;
            couponUlid: string;
            payload: CouponPayload;
        }) => {
            const response = await axios.patch<{
                data: SalesPromotionCoupon;
            }>(
                `${SALES_PROMOTIONS_ENDPOINT}/${ulid}/coupons/${couponUlid}`,
                payload,
            );

            return response.data.data;
        },
        onSuccess: async (_data, variables) => {
            toast.success(t('sales_promotions.toast.coupon_updated'));
            await Promise.all([
                invalidateList(),
                invalidateDetail(variables.ulid),
            ]);
        },
        onError: (error) =>
            handleApiError(error, t('sales_promotions.toast.coupon_failed')),
    });

    const evaluate = useMutation({
        mutationFn: async (payload: EvaluationPayload) => {
            const response = await axios.post<{
                data: PromotionEvaluationResult;
            }>(`${SALES_PROMOTIONS_ENDPOINT}/evaluate`, payload);

            return response.data.data;
        },
        onError: (error) =>
            handleApiError(error, t('sales_promotions.evaluator.error')),
    });

    const redeem = useMutation({
        mutationFn: async ({
            ulid,
            payload,
        }: {
            ulid: string;
            payload: RedemptionPayload;
        }) => {
            const response = await axios.post<{
                data: SalesPromotionRedemption;
            }>(`${SALES_PROMOTIONS_ENDPOINT}/${ulid}/redeem`, payload);

            return response.data.data;
        },
        onSuccess: async (_data, variables) => {
            await Promise.all([
                invalidateList(),
                invalidateDetail(variables.ulid),
                queryClient.invalidateQueries({
                    queryKey: [
                        ...SALES_PROMOTIONS_QUERY_KEY,
                        'redemptions',
                        variables.ulid,
                    ],
                }),
            ]);
        },
    });

    return {
        create,
        update,
        remove,
        createCoupon,
        updateCoupon,
        evaluate,
        redeem,
    };
}
