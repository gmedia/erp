'use client';

import { PageHeader } from '@/components/common/PageHeader';
import {
    StatusActionDialog,
    type StatusActionConfig,
} from '@/components/common/StatusActionDialog';
import { TreasuryCrudDeleteDialog } from '@/components/treasury/TreasuryCrudDeleteDialog';
import { AdminCrudTable } from '@/components/webhooks-api/AdminCrudTable';
import { SecretRevealDialog } from '@/components/webhooks-api/SecretRevealDialog';
import {
    splitSecret,
    useApiAction,
    useSecretReveal,
    useSecretSubmit,
} from '@/components/webhooks-api/useSecretMutations';
import {
    webhookColumns,
    webhookExtraActions,
    type WebhookExtraActionHandlers,
} from '@/components/webhooks/WebhookColumns';
import { WebhookDeliveriesDrawer } from '@/components/webhooks/WebhookDeliveriesDrawer';
import { WebhookForm } from '@/components/webhooks/WebhookForm';
import { useTranslation } from '@/contexts/i18n-context';
import { useCrudPage } from '@/hooks/useCrudPage';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import type {
    WebhookEndpoint,
    WebhookFormData,
    WebhookPayload,
} from '@/types/webhook';
import { formatDateTimeByRegionalSettings } from '@/utils/date-format';
import { useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';

const ENDPOINT = '/api/webhooks';
const QUERY_KEY = ['webhooks'];

type EndpointAction = 'rotate' | 'test' | 'reenable';

interface PendingAction {
    action: EndpointAction;
    item: WebhookEndpoint;
}

export default function WebhooksPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const [deliveriesFor, setDeliveriesFor] = useState<WebhookEndpoint | null>(
        null,
    );
    const [pending, setPending] = useState<PendingAction | null>(null);
    const [graceUntil, setGraceUntil] = useState<string | null>(null);
    const { reveal, show, clear } = useSecretReveal();

    const pageTitle = t('page.webhooks.title');

    const crud = useCrudPage<WebhookEndpoint, WebhookFormData>({
        entityName: 'Webhook Endpoint',
        toastEntityName: pageTitle,
        apiEndpoint: ENDPOINT,
        queryKey: QUERY_KEY,
        identifierKey: 'ulid',
        initialFilters: { search: '' },
        getDeleteMessage: (item) =>
            t('page.webhooks.delete_message', { name: item.name }),
    });

    const submit = useSecretSubmit<WebhookPayload>({
        endpoint: ENDPOINT,
        queryKey: QUERY_KEY,
        secretKey: 'signing_secret',
        entityName: pageTitle,
        onSaved: () => crud.handleFormClose(false),
        onReveal: (secret, mode) => {
            setGraceUntil(null);
            show(secret, mode);
        },
    });

    const endpointAction = useApiAction<PendingAction>({
        queryKey: QUERY_KEY,
        request: async ({ action, item }) => {
            if (action === 'reenable') {
                return (
                    await axios.put(`${ENDPOINT}/${item.ulid}`, {
                        is_active: true,
                    })
                ).data;
            }
            const path = action === 'rotate' ? 'rotate-secret' : 'test-ping';
            const response = await axios.post(
                `${ENDPOINT}/${item.ulid}/${path}`,
            );
            if (action !== 'rotate') return response.data;

            // Secret langsung ke dialog reveal; tidak ikut tersimpan di MutationCache.
            const { secret, rest } = splitSecret(
                response.data,
                'signing_secret',
            );
            if (secret !== null) {
                const endpoint = rest.data as WebhookEndpoint | undefined;
                setGraceUntil(
                    endpoint?.rotation_grace_active
                        ? formatDateTimeByRegionalSettings(
                              endpoint.previous_secret_expires_at,
                          )
                        : null,
                );
                show(secret, 'rotated');
            }

            return rest;
        },
        successMessage: ({ action }) => t(`page.webhooks.${action}_done`),
        errorMessage: t('page.webhooks.action_failed'),
        onSuccess: () => setPending(null),
    });

    const columns = useMemo(() => webhookColumns(), []);

    const extraHandlers = useMemo<WebhookExtraActionHandlers>(
        () => ({
            canEdit: can('webhook.edit'),
            canRotate: can('webhook.rotate'),
            canTest: can('webhook.test'),
            onRotate: (item) => setPending({ action: 'rotate', item }),
            onTest: (item) => setPending({ action: 'test', item }),
            onReenable: (item) => setPending({ action: 'reenable', item }),
            onDeliveries: setDeliveriesFor,
        }),
        [can],
    );

    const dialogConfig: StatusActionConfig<EndpointAction> | undefined = pending
        ? {
              action: pending.action,
              label: t(`page.webhooks.${pending.action}_action`),
              title: t(`page.webhooks.${pending.action}_title`),
              description: t(`page.webhooks.${pending.action}_description`, {
                  name: pending.item.name,
              }),
              confirmLabel: t(`page.webhooks.${pending.action}_confirm`),
          }
        : undefined;

    return (
        <>
            <Helmet>
                <title>{pageTitle}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    { title: t('menu.dashboard'), href: '/dashboard' },
                    { title: t('menu.admin'), href: '#' },
                    { title: pageTitle, href: '/admin/webhooks' },
                ]}
            >
                <div className="flex w-full flex-col gap-3 overflow-x-auto p-4 max-md:gap-0.5 max-md:px-2 max-md:py-1">
                    <PageHeader
                        title={pageTitle}
                        description={t('page.webhooks.description')}
                    />
                    <AdminCrudTable<WebhookEndpoint, WebhookFormData>
                        crud={crud}
                        columns={columns}
                        entityName={pageTitle}
                        searchPlaceholder={{
                            key: 'page.webhooks.search_placeholder',
                            fallback: 'Search endpoint name...',
                        }}
                        onAdd={
                            can('webhook.create') ? crud.handleAdd : undefined
                        }
                        onEdit={crud.handleEdit}
                        onDelete={crud.handleDelete}
                        canEdit={() => can('webhook.edit')}
                        canDelete={() => can('webhook.delete')}
                        getExtraActionItems={(item) =>
                            webhookExtraActions(item, extraHandlers, t)
                        }
                    />
                </div>
            </AppLayout>

            <WebhookForm
                open={crud.isFormOpen}
                onOpenChange={crud.handleFormClose}
                entity={crud.selectedItem}
                isLoading={submit.isPending}
                onSubmit={(payload, companyId) =>
                    submit.mutate({
                        payload,
                        ulid: crud.selectedItem?.ulid ?? null,
                        companyId: companyId || undefined,
                    })
                }
            />

            <SecretRevealDialog
                secret={reveal?.secret ?? null}
                title={t(
                    reveal?.mode === 'rotated'
                        ? 'page.webhooks.reveal_title_rotated'
                        : 'page.webhooks.reveal_title_created',
                )}
                description={t('page.webhooks.reveal_description')}
                warning={t('page.webhooks.reveal_warning')}
                notice={
                    graceUntil
                        ? t('page.webhooks.rotation_banner', {
                              until: graceUntil,
                          })
                        : null
                }
                copyLabel={t('page.webhooks_api.copy')}
                copiedMessage={t('page.webhooks_api.copied')}
                copyFailedMessage={t('page.webhooks_api.copy_failed')}
                closeLabel={t('page.webhooks_api.reveal_close')}
                testIdPrefix="webhook-secret"
                onClose={() => {
                    setGraceUntil(null);
                    clear();
                    submit.reset();
                    endpointAction.reset();
                }}
            />

            <WebhookDeliveriesDrawer
                endpoint={deliveriesFor}
                canReplay={can('webhook.replay')}
                onClose={() => setDeliveriesFor(null)}
            />

            <StatusActionDialog<EndpointAction>
                config={dialogConfig}
                processing={endpointAction.isPending}
                processingLabel={t('common.processing')}
                onConfirm={() => pending && endpointAction.mutate(pending)}
                onCancel={() => setPending(null)}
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
