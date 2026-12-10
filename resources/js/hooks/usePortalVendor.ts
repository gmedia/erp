import portalApi from '@/lib/portal-api';
import type {
    PortalBill,
    PortalPaginated,
    PortalPayment,
    PortalPurchaseOrder,
    PortalVendorSummary,
} from '@/types/portal';
import {
    useMutation,
    useQuery,
    useQueryClient,
    type UseMutationResult,
    type UseQueryResult,
} from '@tanstack/react-query';

/**
 * Query/mutation portal vendor (T5B-PR5, #1296).
 *
 * Seluruh path memakai ULID (Rule 10); FK numerik hanya berada di body submit.
 */

const ROOT_KEY = ['portal-vendor'] as const;

function vendorPath(resource: string): string {
    return `/api/portal/v1/vendor/${resource}`;
}

export function useVendorSummary(
    enabled = true,
): UseQueryResult<PortalVendorSummary> {
    return useQuery({
        queryKey: [...ROOT_KEY, 'summary'],
        queryFn: async () => {
            const response = await portalApi.get<{
                data: PortalVendorSummary;
            }>(vendorPath('summary'));

            return response.data.data;
        },
        enabled,
    });
}

export function useVendorPurchaseOrders(
    page: number,
    perPage = 15,
    enabled = true,
): UseQueryResult<PortalPaginated<PortalPurchaseOrder>> {
    return useQuery({
        queryKey: [...ROOT_KEY, 'purchase-orders', page, perPage],
        queryFn: async () => {
            const response = await portalApi.get<
                PortalPaginated<PortalPurchaseOrder>
            >(vendorPath('purchase-orders'), {
                params: { page, per_page: perPage },
            });

            return response.data;
        },
        enabled,
    });
}

export function useVendorPurchaseOrder(
    ulid: string | null,
): UseQueryResult<PortalPurchaseOrder> {
    return useQuery({
        queryKey: [...ROOT_KEY, 'purchase-order', ulid],
        queryFn: async () => {
            const response = await portalApi.get<{
                data: PortalPurchaseOrder;
            }>(vendorPath(`purchase-orders/${ulid}`));

            return response.data.data;
        },
        enabled: Boolean(ulid),
    });
}

export function useAcknowledgePurchaseOrder(): UseMutationResult<
    PortalPurchaseOrder,
    unknown,
    string
> {
    const queryClient = useQueryClient();

    return useMutation({
        mutationFn: async (ulid: string) => {
            const response = await portalApi.post<{
                data: PortalPurchaseOrder;
            }>(vendorPath(`purchase-orders/${ulid}/acknowledge`));

            return response.data.data;
        },
        onSuccess: (purchaseOrder) => {
            queryClient.setQueryData(
                [...ROOT_KEY, 'purchase-order', purchaseOrder.ulid],
                purchaseOrder,
            );
            void queryClient.invalidateQueries({ queryKey: ROOT_KEY });
        },
    });
}

export function useVendorBills(
    page: number,
    perPage = 15,
): UseQueryResult<PortalPaginated<PortalBill>> {
    return useQuery({
        queryKey: [...ROOT_KEY, 'bills', page, perPage],
        queryFn: async () => {
            const response = await portalApi.get<PortalPaginated<PortalBill>>(
                vendorPath('bills'),
                {
                    params: { page, per_page: perPage },
                },
            );

            return response.data;
        },
    });
}

export function useVendorBill(ulid: string | null): UseQueryResult<PortalBill> {
    return useQuery({
        queryKey: [...ROOT_KEY, 'bill', ulid],
        queryFn: async () => {
            const response = await portalApi.get<{ data: PortalBill }>(
                vendorPath(`bills/${ulid}`),
            );

            return response.data.data;
        },
        enabled: Boolean(ulid),
    });
}

export function useSubmitVendorBill(): UseMutationResult<
    PortalBill,
    unknown,
    Record<string, unknown>
> {
    const queryClient = useQueryClient();

    return useMutation({
        mutationFn: async (payload: Record<string, unknown>) => {
            const response = await portalApi.post<{ data: PortalBill }>(
                vendorPath('bills'),
                payload,
            );

            return response.data.data;
        },
        onSuccess: () => {
            void queryClient.invalidateQueries({ queryKey: ROOT_KEY });
        },
    });
}

export function useVendorPayments(
    page: number,
    perPage = 15,
): UseQueryResult<PortalPaginated<PortalPayment>> {
    return useQuery({
        queryKey: [...ROOT_KEY, 'payments', page, perPage],
        queryFn: async () => {
            const response = await portalApi.get<
                PortalPaginated<PortalPayment>
            >(vendorPath('payments'), {
                params: { page, per_page: perPage },
            });

            return response.data;
        },
    });
}

export function useVendorPayment(
    ulid: string | null,
): UseQueryResult<PortalPayment> {
    return useQuery({
        queryKey: [...ROOT_KEY, 'payment', ulid],
        queryFn: async () => {
            const response = await portalApi.get<{ data: PortalPayment }>(
                vendorPath(`payments/${ulid}`),
            );

            return response.data.data;
        },
        enabled: Boolean(ulid),
    });
}
