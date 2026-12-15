'use client';

import {
    type MarketplaceConnection,
    type MarketplaceOrderSyncSummary,
    type MarketplacePaginatedResponse,
    type MarketplaceProductMapping,
    type MarketplaceSyncKind,
    type MarketplaceSyncLog,
    type MarketplaceSyncSummary,
} from '@/components/marketplace/marketplace-helpers';
import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { handleApiError } from '@/utils/errorHandling';
import {
    useMutation,
    useQuery,
    useQueryClient,
    type QueryClient,
    type QueryKey,
} from '@tanstack/react-query';
import { toast } from 'sonner';

export const MARKETPLACE_CONNECTIONS_KEY = 'marketplace-connections';
export const MARKETPLACE_CONNECTION_KEY = 'marketplace-connection';
export const MARKETPLACE_MAPPINGS_KEY = 'marketplace-product-mappings';
export const MARKETPLACE_LOGS_KEY = 'marketplace-sync-logs';

export type MarketplaceConnectionQuery = {
    page: number;
    per_page: number;
    q?: string;
    provider?: string;
    is_active?: string;
};

export type MarketplaceMappingQuery = {
    page: number;
    per_page: number;
    q?: string;
};

export type MarketplaceLogQuery = {
    page: number;
    per_page: number;
    direction?: string;
    status?: string;
    entity_type?: string;
};

function useMarketplacePaginatedQuery<T, P extends object>(
    queryKey: QueryKey,
    url: string,
    params: P,
    enabled = true,
) {
    return useQuery<MarketplacePaginatedResponse<T>>({
        queryKey,
        enabled,
        queryFn: async () => {
            const { data } = await axios.get(url, { params });

            return data as MarketplacePaginatedResponse<T>;
        },
    });
}

function invalidateMarketplaceQueries(
    queryClient: QueryClient,
    queryKeys: QueryKey[],
): void {
    for (const queryKey of queryKeys) {
        void queryClient.invalidateQueries({ queryKey });
    }
}

export function useMarketplaceConnections(
    params: MarketplaceConnectionQuery,
    enabled = true,
) {
    return useMarketplacePaginatedQuery<
        MarketplaceConnection,
        MarketplaceConnectionQuery
    >(
        [MARKETPLACE_CONNECTIONS_KEY, params],
        '/api/marketplace/connections',
        params,
        enabled,
    );
}

export function useMarketplaceConnection(ulid: string | null) {
    return useQuery<MarketplaceConnection>({
        queryKey: [MARKETPLACE_CONNECTION_KEY, ulid],
        enabled: Boolean(ulid),
        retry: false,
        queryFn: async () => {
            const { data } = await axios.get(
                `/api/marketplace/connections/${ulid}`,
            );

            return (data as { data: MarketplaceConnection }).data;
        },
    });
}

type SaveConnectionVariables = {
    ulid?: string;
    payload: Record<string, unknown>;
};

export function useSaveMarketplaceConnection(onSaved?: () => void) {
    const queryClient = useQueryClient();
    const { t } = useTranslation();

    return useMutation({
        mutationFn: async ({ ulid, payload }: SaveConnectionVariables) => {
            const response = ulid
                ? await axios.put(
                      `/api/marketplace/connections/${ulid}`,
                      payload,
                  )
                : await axios.post('/api/marketplace/connections', payload);

            return (response.data as { data: MarketplaceConnection }).data;
        },
        onSuccess: (_connection, variables) => {
            toast.success(
                t(
                    variables.ulid
                        ? 'page.marketplace_connections.updated_success'
                        : 'page.marketplace_connections.created_success',
                ),
            );
            const queryKeys: QueryKey[] = [[MARKETPLACE_CONNECTIONS_KEY]];

            if (variables.ulid) {
                queryKeys.push([MARKETPLACE_CONNECTION_KEY, variables.ulid]);
            }

            invalidateMarketplaceQueries(queryClient, queryKeys);
            onSaved?.();
        },
        onError: (error) => {
            handleApiError(
                error,
                t('page.marketplace_connections.save_failed'),
            );
        },
    });
}

export function useDeleteMarketplaceConnection(onDeleted?: () => void) {
    const queryClient = useQueryClient();
    const { t } = useTranslation();

    return useMutation({
        mutationFn: async (ulid: string) => {
            await axios.delete(`/api/marketplace/connections/${ulid}`);
        },
        onSuccess: () => {
            toast.success(t('page.marketplace_connections.deleted_success'));
            invalidateMarketplaceQueries(queryClient, [
                [MARKETPLACE_CONNECTIONS_KEY],
            ]);
            onDeleted?.();
        },
        onError: (error) => {
            handleApiError(
                error,
                t('page.marketplace_connections.delete_failed'),
            );
        },
    });
}

type ConnectionTestMessages = {
    success: string;
    failed: string;
    error: string;
};

function useConnectionTestMutation(
    endpoint: (ulid: string) => string,
    messages: ConnectionTestMessages,
) {
    const { t } = useTranslation();

    return useMutation({
        mutationFn: async (ulid: string) => {
            const response = await axios.post(endpoint(ulid));
            const payload = response.data as {
                data?: { connected?: boolean };
            };

            return Boolean(payload.data?.connected);
        },
        onSuccess: (connected) => {
            if (!connected) {
                toast.error(t(messages.failed));

                return;
            }

            toast.success(t(messages.success));
        },
        onError: (error) => handleApiError(error, t(messages.error)),
    });
}

export function useTestMarketplaceConnection() {
    return useConnectionTestMutation(
        (ulid) => `/api/marketplace/connections/${ulid}/test-connection`,
        {
            success: 'page.marketplace_connections.test_connection_success',
            failed: 'page.marketplace_connections.test_connection_failed',
            error: 'page.marketplace_connections.test_connection_error',
        },
    );
}

export function useMarketplaceProductMappings(
    connectionUlid: string | null,
    params: MarketplaceMappingQuery,
    enabled = true,
) {
    return useMarketplacePaginatedQuery<
        MarketplaceProductMapping,
        MarketplaceMappingQuery
    >(
        [MARKETPLACE_MAPPINGS_KEY, connectionUlid, params],
        `/api/marketplace/connections/${connectionUlid}/product-mappings`,
        params,
        Boolean(connectionUlid) && enabled,
    );
}

type SaveMappingVariables = {
    mappingUlid?: string;
    payload: Record<string, unknown>;
};

export function useSaveMarketplaceProductMapping(
    connectionUlid: string,
    onSaved?: () => void,
) {
    const queryClient = useQueryClient();
    const { t } = useTranslation();

    return useMutation({
        mutationFn: async ({ mappingUlid, payload }: SaveMappingVariables) => {
            const response = mappingUlid
                ? await axios.put(
                      `/api/marketplace/connections/${connectionUlid}/product-mappings/${mappingUlid}`,
                      payload,
                  )
                : await axios.post(
                      `/api/marketplace/connections/${connectionUlid}/product-mappings`,
                      payload,
                  );

            return (response.data as { data: MarketplaceProductMapping }).data;
        },
        onSuccess: (_mapping, variables) => {
            toast.success(
                t(
                    variables.mappingUlid
                        ? 'page.marketplace_connections.mapping_updated_success'
                        : 'page.marketplace_connections.mapping_created_success',
                ),
            );
            invalidateMarketplaceQueries(queryClient, [
                [MARKETPLACE_MAPPINGS_KEY, connectionUlid],
                [MARKETPLACE_CONNECTION_KEY, connectionUlid],
                [MARKETPLACE_CONNECTIONS_KEY],
            ]);
            onSaved?.();
        },
        onError: (error) => {
            handleApiError(
                error,
                t('page.marketplace_connections.mapping_save_failed'),
            );
        },
    });
}

export function useDeleteMarketplaceProductMapping(
    connectionUlid: string,
    onDeleted?: () => void,
) {
    const queryClient = useQueryClient();
    const { t } = useTranslation();

    return useMutation({
        mutationFn: async (mappingUlid: string) => {
            await axios.delete(
                `/api/marketplace/connections/${connectionUlid}/product-mappings/${mappingUlid}`,
            );
        },
        onSuccess: () => {
            toast.success(
                t('page.marketplace_connections.mapping_deleted_success'),
            );
            invalidateMarketplaceQueries(queryClient, [
                [MARKETPLACE_MAPPINGS_KEY, connectionUlid],
                [MARKETPLACE_CONNECTION_KEY, connectionUlid],
            ]);
            onDeleted?.();
        },
        onError: (error) => {
            handleApiError(
                error,
                t('page.marketplace_connections.mapping_delete_failed'),
            );
        },
    });
}

export function useMarketplaceSyncLogs(
    connectionUlid: string | null,
    params: MarketplaceLogQuery,
    enabled = true,
) {
    return useMarketplacePaginatedQuery<
        MarketplaceSyncLog,
        MarketplaceLogQuery
    >(
        [MARKETPLACE_LOGS_KEY, connectionUlid, params],
        `/api/marketplace/connections/${connectionUlid}/sync-logs`,
        params,
        Boolean(connectionUlid) && enabled,
    );
}

type TriggerSyncResponse = MarketplaceSyncSummary | MarketplaceOrderSyncSummary;

export function useTriggerMarketplaceSync(connectionUlid: string) {
    const queryClient = useQueryClient();
    const { t } = useTranslation();

    return useMutation({
        mutationFn: async (kind: MarketplaceSyncKind) => {
            const { data } = await axios.post(
                `/api/marketplace/connections/${connectionUlid}/sync-${kind}`,
            );

            return {
                kind,
                summary: (data as { data: TriggerSyncResponse }).data,
            };
        },
        onSuccess: ({ kind, summary }) => {
            if (kind === 'orders') {
                const orderSummary = summary as MarketplaceOrderSyncSummary;
                toast.success(
                    t('page.marketplace_connections.sync_orders_result', {
                        fetched: String(orderSummary.fetched ?? 0),
                        imported: String(orderSummary.imported ?? 0),
                    }),
                );
            } else {
                const pushSummary = summary as MarketplaceSyncSummary;
                toast.success(
                    t(
                        kind === 'stock'
                            ? 'page.marketplace_connections.sync_stock_result'
                            : 'page.marketplace_connections.sync_prices_result',
                        {
                            total: String(pushSummary.total ?? 0),
                            success: String(pushSummary.success ?? 0),
                            failed: String(pushSummary.failed ?? 0),
                        },
                    ),
                );
            }

            invalidateMarketplaceQueries(queryClient, [
                [MARKETPLACE_LOGS_KEY, connectionUlid],
                [MARKETPLACE_CONNECTION_KEY, connectionUlid],
                [MARKETPLACE_CONNECTIONS_KEY],
            ]);
        },
        onError: (error) => {
            handleApiError(
                error,
                t('page.marketplace_connections.sync_failed'),
            );
        },
    });
}
