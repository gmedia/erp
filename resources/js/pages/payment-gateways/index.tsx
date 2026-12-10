'use client';

import {
    paymentGatewayColumns,
    paymentGatewayExtraActions,
    type PaymentGatewayExtraActionHandlers,
} from '@/components/payment-gateways/PaymentGatewayColumns';
import { PaymentGatewayForm } from '@/components/payment-gateways/PaymentGatewayForm';
import { TreasuryCrudDeleteDialog } from '@/components/treasury/TreasuryCrudDeleteDialog';
import { AdminCrudPage } from '@/components/webhooks-api/AdminCrudPage';
import { useTranslation } from '@/contexts/i18n-context';
import { useClipboard } from '@/hooks/use-clipboard';
import { useCrudPage } from '@/hooks/useCrudPage';
import { usePermissions } from '@/hooks/usePermissions';
import axios from '@/lib/axios';
import type {
    PaymentGatewayConfig,
    PaymentGatewayDriverCatalog,
    PaymentGatewayFormData,
    PaymentGatewayPayload,
} from '@/types/payment-gateway';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useMemo } from 'react';
import { toast } from 'sonner';

const ENDPOINT = '/api/payment-gateway-configs';
const QUERY_KEY = ['payment-gateway-configs'];

export default function PaymentGatewaysPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();
    const [, copy] = useClipboard();
    const pageTitle = t('page.payment_gateways.title');

    const catalogQuery = useQuery({
        queryKey: [...QUERY_KEY, 'catalog'],
        staleTime: 300_000,
        retry: false,
        queryFn: async () => {
            const response = await axios.get(`${ENDPOINT}/catalog`);

            return (response.data?.data ?? []) as PaymentGatewayDriverCatalog[];
        },
    });

    const crud = useCrudPage<PaymentGatewayConfig, PaymentGatewayFormData>({
        entityName: 'Payment Gateway',
        toastEntityName: pageTitle,
        apiEndpoint: ENDPOINT,
        queryKey: QUERY_KEY,
        identifierKey: 'ulid',
        initialFilters: { search: '' },
        getDeleteMessage: (item) =>
            t('page.payment_gateways.delete_message', {
                name: item.display_label,
            }),
    });

    const save = useMutation({
        mutationFn: async ({
            payload,
            ulid,
        }: {
            payload: PaymentGatewayPayload;
            ulid: string | null;
        }) =>
            ulid === null
                ? axios.post(ENDPOINT, payload)
                : axios.put(`${ENDPOINT}/${ulid}`, payload),
        onSuccess: (_data, variables) => {
            void queryClient.invalidateQueries({ queryKey: QUERY_KEY });
            toast.success(
                variables.ulid === null
                    ? t('crud_toast.created', { entity: pageTitle })
                    : t('crud_toast.updated', { entity: pageTitle }),
            );
            crud.handleFormClose(false);
        },
        onError: (_error, variables) => {
            toast.error(
                t(
                    variables.ulid === null
                        ? 'crud_toast.create_failed'
                        : 'crud_toast.update_failed',
                    { entity: pageTitle },
                ),
            );
        },
    });

    const toggle = useMutation({
        mutationFn: async (item: PaymentGatewayConfig) =>
            axios.put(`${ENDPOINT}/${item.ulid}`, {
                is_active: !item.is_active,
            }),
        onSuccess: () => {
            void queryClient.invalidateQueries({ queryKey: QUERY_KEY });
            toast.success(t('page.payment_gateways.toggled'));
        },
        onError: () => {
            toast.error(t('page.payment_gateways.toggle_failed'));
        },
    });

    const columns = useMemo(() => paymentGatewayColumns(), []);

    const extraHandlers = useMemo<PaymentGatewayExtraActionHandlers>(
        () => ({
            canEdit: can('payment_gateway_config.edit'),
            onCopyWebhook: (item) => {
                void copy(item.webhook_url).then((ok) =>
                    ok
                        ? toast.success(
                              t('page.payment_gateways.webhook_copied'),
                          )
                        : toast.error(t('page.payment_gateways.copy_failed')),
                );
            },
            onToggleActive: (item) => toggle.mutate(item),
        }),
        [can, copy, t, toggle],
    );

    return (
        <>
            <AdminCrudPage<PaymentGatewayConfig, PaymentGatewayFormData>
                crud={crud}
                columns={columns}
                pageTitle={pageTitle}
                description={t('page.payment_gateways.description')}
                href="/admin/payment-gateways"
                searchPlaceholder={{
                    key: 'page.payment_gateways.search_placeholder',
                    fallback: 'Search gateway label...',
                }}
                permissions={{
                    create: 'payment_gateway_config.create',
                    edit: 'payment_gateway_config.edit',
                    delete: 'payment_gateway_config.delete',
                }}
                getExtraActionItems={(item) =>
                    paymentGatewayExtraActions(item, extraHandlers, t)
                }
            />

            <PaymentGatewayForm
                open={crud.isFormOpen}
                onOpenChange={crud.handleFormClose}
                entity={crud.selectedItem}
                catalog={catalogQuery.data ?? []}
                isLoading={save.isPending}
                onSubmit={(payload) =>
                    save.mutate({
                        payload,
                        ulid: crud.selectedItem?.ulid ?? null,
                    })
                }
            />

            <TreasuryCrudDeleteDialog
                itemToDelete={crud.itemToDelete}
                handleDeleteConfirm={crud.handleDeleteConfirm}
                handleDeleteCancel={crud.handleDeleteCancel}
                isDeleting={crud.isDeleting}
                getDeleteMessage={crud.getDeleteMessage}
            />
        </>
    );
}
