import { usePortalAuth } from '@/contexts/portal-auth-context';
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
 *
 * Setiap key di-scope ULID akun portal aktif dan query hanya berjalan untuk akun
 * `supplier` (#1296): cache vendor A tidak pernah dibaca oleh vendor B setelah
 * logout/login di SPA yang sama.
 */

const ROOT_KEY = ['portal-vendor'] as const;

function useVendorAccountScope(): {
    accountKey: string;
    isSupplier: boolean;
} {
    const { account } = usePortalAuth();

    return {
        accountKey: account?.ulid ?? 'guest',
        isSupplier: account !== null && account.portal_type === 'supplier',
    };
}

function vendorPath(resource: string): string {
    return `/api/portal/v1/vendor/${resource}`;
}

export function useVendorSummary(
    enabled = true,
): UseQueryResult<PortalVendorSummary> {
    const { accountKey, isSupplier } = useVendorAccountScope();

    return useQuery({
        queryKey: [...ROOT_KEY, accountKey, 'summary'],
        queryFn: async () => {
            const response = await portalApi.get<{
                data: PortalVendorSummary;
            }>(vendorPath('summary'));

            return response.data.data;
        },
        enabled: enabled && isSupplier,
    });
}

export function useVendorPurchaseOrders(
    page: number,
    perPage = 15,
    enabled = true,
): UseQueryResult<PortalPaginated<PortalPurchaseOrder>> {
    const { accountKey, isSupplier } = useVendorAccountScope();

    return useQuery({
        queryKey: [...ROOT_KEY, accountKey, 'purchase-orders', page, perPage],
        queryFn: async () => {
            const response = await portalApi.get<
                PortalPaginated<PortalPurchaseOrder>
            >(vendorPath('purchase-orders'), {
                params: { page, per_page: perPage },
            });

            return response.data;
        },
        enabled: enabled && isSupplier,
    });
}

export function useVendorPurchaseOrder(
    ulid: string | null,
): UseQueryResult<PortalPurchaseOrder> {
    const { accountKey, isSupplier } = useVendorAccountScope();

    return useQuery({
        queryKey: [...ROOT_KEY, accountKey, 'purchase-order', ulid],
        queryFn: async () => {
            const response = await portalApi.get<{
                data: PortalPurchaseOrder;
            }>(vendorPath(`purchase-orders/${ulid}`));

            return response.data.data;
        },
        enabled: isSupplier && Boolean(ulid),
    });
}

export function useAcknowledgePurchaseOrder(): UseMutationResult<
    PortalPurchaseOrder,
    unknown,
    string
> {
    const queryClient = useQueryClient();
    const { accountKey } = useVendorAccountScope();

    return useMutation({
        mutationFn: async (ulid: string) => {
            const response = await portalApi.post<{
                data: PortalPurchaseOrder;
            }>(vendorPath(`purchase-orders/${ulid}/acknowledge`));

            return response.data.data;
        },
        onSuccess: (purchaseOrder) => {
            queryClient.setQueryData(
                [...ROOT_KEY, accountKey, 'purchase-order', purchaseOrder.ulid],
                purchaseOrder,
            );
            void queryClient.invalidateQueries({
                queryKey: [...ROOT_KEY, accountKey],
            });
        },
    });
}

export function useVendorBills(
    page: number,
    perPage = 15,
): UseQueryResult<PortalPaginated<PortalBill>> {
    const { accountKey, isSupplier } = useVendorAccountScope();

    return useQuery({
        queryKey: [...ROOT_KEY, accountKey, 'bills', page, perPage],
        queryFn: async () => {
            const response = await portalApi.get<PortalPaginated<PortalBill>>(
                vendorPath('bills'),
                {
                    params: { page, per_page: perPage },
                },
            );

            return response.data;
        },
        enabled: isSupplier,
    });
}

export function useVendorBill(ulid: string | null): UseQueryResult<PortalBill> {
    const { accountKey, isSupplier } = useVendorAccountScope();

    return useQuery({
        queryKey: [...ROOT_KEY, accountKey, 'bill', ulid],
        queryFn: async () => {
            const response = await portalApi.get<{ data: PortalBill }>(
                vendorPath(`bills/${ulid}`),
            );

            return response.data.data;
        },
        enabled: isSupplier && Boolean(ulid),
    });
}

export function useSubmitVendorBill(): UseMutationResult<
    PortalBill,
    unknown,
    Record<string, unknown>
> {
    const queryClient = useQueryClient();
    const { accountKey } = useVendorAccountScope();

    return useMutation({
        mutationFn: async (payload: Record<string, unknown>) => {
            const response = await portalApi.post<{ data: PortalBill }>(
                vendorPath('bills'),
                payload,
            );

            return response.data.data;
        },
        onSuccess: () => {
            void queryClient.invalidateQueries({
                queryKey: [...ROOT_KEY, accountKey],
            });
        },
    });
}

export function useVendorPayments(
    page: number,
    perPage = 15,
): UseQueryResult<PortalPaginated<PortalPayment>> {
    const { accountKey, isSupplier } = useVendorAccountScope();

    return useQuery({
        queryKey: [...ROOT_KEY, accountKey, 'payments', page, perPage],
        queryFn: async () => {
            const response = await portalApi.get<
                PortalPaginated<PortalPayment>
            >(vendorPath('payments'), {
                params: { page, per_page: perPage },
            });

            return response.data;
        },
        enabled: isSupplier,
    });
}

export function useVendorPayment(
    ulid: string | null,
): UseQueryResult<PortalPayment> {
    const { accountKey, isSupplier } = useVendorAccountScope();

    return useQuery({
        queryKey: [...ROOT_KEY, accountKey, 'payment', ulid],
        queryFn: async () => {
            const response = await portalApi.get<{ data: PortalPayment }>(
                vendorPath(`payments/${ulid}`),
            );

            return response.data.data;
        },
        enabled: isSupplier && Boolean(ulid),
    });
}
