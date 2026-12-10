'use client';

import portalAxios from '@/lib/portal-axios';
import type {
    PortalInvoice,
    PortalInvoiceDetail,
    PortalOrder,
    PortalOrderDetail,
    PortalPaginated,
    PortalPaymentChannels,
    PortalPaymentIntent,
    PortalReceipt,
    PortalReceiptDetail,
    PortalSummary,
} from '@/types/portal';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';

const PORTAL_KEY = ['portal'] as const;

export interface PublicBranding {
    companyName: string;
    companyLogoUrl: string | null;
}

export function usePublicBranding() {
    return useQuery({
        queryKey: ['public-branding'],
        staleTime: 300_000,
        retry: false,
        queryFn: async () => {
            const response =
                await portalAxios.get<PublicBranding>('/api/app-config');

            return response.data;
        },
    });
}

interface PortalListParams {
    search?: string;
    status?: string;
}

function listParams(params: PortalListParams): Record<string, string> {
    const query: Record<string, string> = { per_page: '100' };

    if (params.search?.trim()) {
        query.search = params.search.trim();
    }

    if (params.status) {
        query.status = params.status;
    }

    return query;
}

async function fetchList<T>(
    path: string,
    params: PortalListParams,
): Promise<T[]> {
    const response = await portalAxios.get<PortalPaginated<T>>(path, {
        params: listParams(params),
    });

    return response.data?.data ?? [];
}

export function usePortalSummary(enabled = true) {
    return useQuery({
        queryKey: [...PORTAL_KEY, 'summary'],
        enabled,
        retry: false,
        staleTime: 30_000,
        queryFn: async () => {
            const response = await portalAxios.get<{ data: PortalSummary }>(
                '/api/portal/v1/customer/summary',
            );

            return response.data.data;
        },
    });
}

export function usePortalInvoices(params: PortalListParams, enabled = true) {
    return useQuery({
        queryKey: [...PORTAL_KEY, 'invoices', params],
        enabled,
        retry: false,
        queryFn: () =>
            fetchList<PortalInvoice>(
                '/api/portal/v1/customer/invoices',
                params,
            ),
    });
}

export function usePortalOrders(params: PortalListParams, enabled = true) {
    return useQuery({
        queryKey: [...PORTAL_KEY, 'orders', params],
        enabled,
        retry: false,
        queryFn: () =>
            fetchList<PortalOrder>('/api/portal/v1/customer/orders', params),
    });
}

export function usePortalReceipts(params: PortalListParams, enabled = true) {
    return useQuery({
        queryKey: [...PORTAL_KEY, 'receipts', params],
        enabled,
        retry: false,
        queryFn: () =>
            fetchList<PortalReceipt>(
                '/api/portal/v1/customer/receipts',
                params,
            ),
    });
}

export function usePortalInvoiceDetail(ulid: string | null) {
    return useQuery({
        queryKey: [...PORTAL_KEY, 'invoice', ulid],
        enabled: ulid !== null,
        retry: false,
        queryFn: async () => {
            const response = await portalAxios.get<{
                data: PortalInvoiceDetail;
            }>(`/api/portal/v1/customer/invoices/${ulid}`);

            return response.data.data;
        },
    });
}

export function usePortalOrderDetail(ulid: string | null) {
    return useQuery({
        queryKey: [...PORTAL_KEY, 'order', ulid],
        enabled: ulid !== null,
        retry: false,
        queryFn: async () => {
            const response = await portalAxios.get<{ data: PortalOrderDetail }>(
                `/api/portal/v1/customer/orders/${ulid}`,
            );

            return response.data.data;
        },
    });
}

export function usePortalReceiptDetail(ulid: string | null) {
    return useQuery({
        queryKey: [...PORTAL_KEY, 'receipt', ulid],
        enabled: ulid !== null,
        retry: false,
        queryFn: async () => {
            const response = await portalAxios.get<{
                data: PortalReceiptDetail;
            }>(`/api/portal/v1/customer/receipts/${ulid}`);

            return response.data.data;
        },
    });
}

export function usePortalTaxInvoiceDownload() {
    return useMutation({
        mutationFn: async ({
            invoiceUlid,
            invoiceNumber,
        }: {
            invoiceUlid: string;
            invoiceNumber: string;
        }) => {
            const response = await portalAxios.get(
                `/api/portal/v1/customer/invoices/${invoiceUlid}/tax-invoice`,
            );
            const blob = new Blob(
                [JSON.stringify(response.data?.data ?? [], null, 2)],
                { type: 'application/json' },
            );
            const url = URL.createObjectURL(blob);
            const anchor = document.createElement('a');
            anchor.href = url;
            anchor.download = `tax-invoice-${invoiceNumber}.json`;
            anchor.click();
            URL.revokeObjectURL(url);
        },
    });
}

export function usePortalPaymentChannels(enabled: boolean) {
    return useQuery({
        queryKey: [...PORTAL_KEY, 'payment-channels'],
        enabled,
        retry: false,
        staleTime: 60_000,
        queryFn: async () => {
            const response = await portalAxios.get<{
                data: PortalPaymentChannels;
            }>('/api/portal/v1/customer/payment-channels');

            return response.data.data;
        },
    });
}

interface PayInvoiceVariables {
    invoiceUlid: string;
    channelCategory: string;
    channelCode: string;
    idempotencyKey: string;
}

export function usePortalPayInvoice() {
    const queryClient = useQueryClient();

    return useMutation({
        mutationFn: async (variables: PayInvoiceVariables) => {
            const response = await portalAxios.post<{
                data: PortalPaymentIntent;
                reused: boolean;
            }>(
                `/api/portal/v1/customer/invoices/${variables.invoiceUlid}/pay`,
                {
                    channel_category: variables.channelCategory,
                    channel_code: variables.channelCode,
                    idempotency_key: variables.idempotencyKey,
                },
            );

            return response.data.data;
        },
        onSuccess: (_intent, variables) => {
            void queryClient.invalidateQueries({
                queryKey: [...PORTAL_KEY, 'invoice', variables.invoiceUlid],
            });
            void queryClient.invalidateQueries({
                queryKey: [...PORTAL_KEY, 'summary'],
            });
            void queryClient.invalidateQueries({
                queryKey: [...PORTAL_KEY, 'invoices'],
            });
        },
    });
}
