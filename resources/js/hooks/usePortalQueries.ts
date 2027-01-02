'use client';

import { usePortalAuth } from '@/contexts/portal-auth-context';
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
    PortalSupportTicket,
    PortalSupportTicketComment,
    PortalSupportTicketCreatePayload,
    PortalSupportTicketDetail,
} from '@/types/portal';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';

const PORTAL_KEY = ['portal'] as const;

export interface PublicBranding {
    companyName: string;
    companyLogoUrl: string | null;
}

/**
 * Scope cache per akun portal (#1294).
 *
 * Key query diawali ULID akun aktif sehingga cache Customer A tidak pernah
 * dibaca sebagai milik Customer B setelah logout/login di SPA yang sama.
 * Query hanya berjalan untuk akun bertipe `customer`.
 */
function usePortalAccountScope(): {
    accountKey: string;
    isCustomer: boolean;
} {
    const { account } = usePortalAuth();

    return {
        accountKey: account?.ulid ?? 'guest',
        isCustomer: account !== null && account.portal_type === 'customer',
    };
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
    const { accountKey, isCustomer } = usePortalAccountScope();

    return useQuery({
        queryKey: [...PORTAL_KEY, accountKey, 'summary'],
        enabled: enabled && isCustomer,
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
    const { accountKey, isCustomer } = usePortalAccountScope();

    return useQuery({
        queryKey: [...PORTAL_KEY, accountKey, 'invoices', params],
        enabled: enabled && isCustomer,
        retry: false,
        queryFn: () =>
            fetchList<PortalInvoice>(
                '/api/portal/v1/customer/invoices',
                params,
            ),
    });
}

export function usePortalOrders(params: PortalListParams, enabled = true) {
    const { accountKey, isCustomer } = usePortalAccountScope();

    return useQuery({
        queryKey: [...PORTAL_KEY, accountKey, 'orders', params],
        enabled: enabled && isCustomer,
        retry: false,
        queryFn: () =>
            fetchList<PortalOrder>('/api/portal/v1/customer/orders', params),
    });
}

export function usePortalReceipts(params: PortalListParams, enabled = true) {
    const { accountKey, isCustomer } = usePortalAccountScope();

    return useQuery({
        queryKey: [...PORTAL_KEY, accountKey, 'receipts', params],
        enabled: enabled && isCustomer,
        retry: false,
        queryFn: () =>
            fetchList<PortalReceipt>(
                '/api/portal/v1/customer/receipts',
                params,
            ),
    });
}

export function usePortalSupportTickets(
    params: PortalListParams,
    enabled = true,
) {
    const { accountKey, isCustomer } = usePortalAccountScope();

    return useQuery({
        queryKey: [...PORTAL_KEY, accountKey, 'support-tickets', params],
        enabled: enabled && isCustomer,
        retry: false,
        queryFn: () =>
            fetchList<PortalSupportTicket>(
                '/api/portal/v1/customer/support-tickets',
                params,
            ),
    });
}

export function usePortalSupportTicketDetail(ulid: string | null) {
    const { accountKey, isCustomer } = usePortalAccountScope();

    return useQuery({
        queryKey: [...PORTAL_KEY, accountKey, 'support-ticket', ulid],
        enabled: isCustomer && ulid !== null,
        retry: false,
        queryFn: async () => {
            const response = await portalAxios.get<{
                data: PortalSupportTicketDetail;
            }>(`/api/portal/v1/customer/support-tickets/${ulid}`);

            return response.data.data;
        },
    });
}

export function usePortalCreateSupportTicket() {
    const queryClient = useQueryClient();
    const { accountKey } = usePortalAccountScope();

    return useMutation({
        mutationFn: async (payload: PortalSupportTicketCreatePayload) => {
            const response = await portalAxios.post<{
                data: PortalSupportTicket;
            }>('/api/portal/v1/customer/support-tickets', payload);

            return response.data.data;
        },
        onSuccess: () => {
            void queryClient.invalidateQueries({
                queryKey: [...PORTAL_KEY, accountKey, 'support-tickets'],
            });
        },
    });
}

export function usePortalAddSupportTicketComment() {
    const queryClient = useQueryClient();
    const { accountKey } = usePortalAccountScope();

    return useMutation({
        mutationFn: async ({
            ticketUlid,
            body,
        }: {
            ticketUlid: string;
            body: string;
        }) => {
            const response = await portalAxios.post<{
                data: PortalSupportTicketComment;
            }>(
                `/api/portal/v1/customer/support-tickets/${ticketUlid}/comments`,
                { body },
            );

            return response.data.data;
        },
        onSuccess: (_comment, variables) => {
            void queryClient.invalidateQueries({
                queryKey: [
                    ...PORTAL_KEY,
                    accountKey,
                    'support-ticket',
                    variables.ticketUlid,
                ],
            });
            void queryClient.invalidateQueries({
                queryKey: [...PORTAL_KEY, accountKey, 'support-tickets'],
            });
        },
    });
}

export function usePortalInvoiceDetail(ulid: string | null) {
    const { accountKey, isCustomer } = usePortalAccountScope();

    return useQuery({
        queryKey: [...PORTAL_KEY, accountKey, 'invoice', ulid],
        enabled: isCustomer && ulid !== null,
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
    const { accountKey, isCustomer } = usePortalAccountScope();

    return useQuery({
        queryKey: [...PORTAL_KEY, accountKey, 'order', ulid],
        enabled: isCustomer && ulid !== null,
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
    const { accountKey, isCustomer } = usePortalAccountScope();

    return useQuery({
        queryKey: [...PORTAL_KEY, accountKey, 'receipt', ulid],
        enabled: isCustomer && ulid !== null,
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
    const { accountKey, isCustomer } = usePortalAccountScope();

    return useQuery({
        queryKey: [...PORTAL_KEY, accountKey, 'payment-channels'],
        enabled: enabled && isCustomer,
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
    const { accountKey } = usePortalAccountScope();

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
                queryKey: [
                    ...PORTAL_KEY,
                    accountKey,
                    'invoice',
                    variables.invoiceUlid,
                ],
            });
            void queryClient.invalidateQueries({
                queryKey: [...PORTAL_KEY, accountKey, 'summary'],
            });
            void queryClient.invalidateQueries({
                queryKey: [...PORTAL_KEY, accountKey, 'invoices'],
            });
        },
    });
}
