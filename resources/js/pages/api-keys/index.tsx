'use client';

import {
    apiKeyColumns,
    apiKeyExtraActions,
    type ApiKeyExtraActionHandlers,
} from '@/components/api-keys/ApiKeyColumns';
import { ApiKeyForm } from '@/components/api-keys/ApiKeyForm';
import { ApiKeyUsageDrawer } from '@/components/api-keys/ApiKeyUsageDrawer';
import { PageHeader } from '@/components/common/PageHeader';
import {
    StatusActionDialog,
    type StatusActionConfig,
} from '@/components/common/StatusActionDialog';
import { TreasuryCrudDeleteDialog } from '@/components/treasury/TreasuryCrudDeleteDialog';
import { AdminCrudTable } from '@/components/webhooks-api/AdminCrudTable';
import { SecretRevealDialog } from '@/components/webhooks-api/SecretRevealDialog';
import { useCompanyNames } from '@/components/webhooks-api/useCompanyNames';
import {
    splitSecret,
    useApiAction,
    useSecretReveal,
    useSecretSubmit,
} from '@/components/webhooks-api/useSecretMutations';
import { useTranslation } from '@/contexts/i18n-context';
import { useCrudPage } from '@/hooks/useCrudPage';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import type { ApiKey, ApiKeyFormData, ApiKeyPayload } from '@/types/api-key';
import { useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';

const ENDPOINT = '/api/api-keys';
const QUERY_KEY = ['api-keys'];

type KeyAction = 'rotate' | 'revoke';

export default function ApiKeysPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const companyNames = useCompanyNames();
    const [usageKey, setUsageKey] = useState<ApiKey | null>(null);
    const [pending, setPending] = useState<{
        action: KeyAction;
        item: ApiKey;
    } | null>(null);
    const { reveal, show, clear } = useSecretReveal();

    const pageTitle = t('page.api_keys.title');

    const crud = useCrudPage<ApiKey, ApiKeyFormData>({
        entityName: 'API Key',
        toastEntityName: pageTitle,
        apiEndpoint: ENDPOINT,
        queryKey: QUERY_KEY,
        identifierKey: 'ulid',
        initialFilters: { search: '' },
        getDeleteMessage: (item) =>
            t('page.api_keys.delete_message', { name: item.name }),
    });

    const submit = useSecretSubmit<ApiKeyPayload>({
        endpoint: ENDPOINT,
        queryKey: QUERY_KEY,
        secretKey: 'plain_text_key',
        entityName: pageTitle,
        onSaved: () => crud.handleFormClose(false),
        onReveal: show,
    });

    const keyAction = useApiAction<{ action: KeyAction; item: ApiKey }>({
        queryKey: QUERY_KEY,
        request: async ({ action, item }) => {
            const response = await axios.post(
                `${ENDPOINT}/${item.ulid}/${action}`,
            );
            // Secret langsung ke dialog reveal; tidak ikut tersimpan di MutationCache.
            const { secret, rest } = splitSecret(
                response.data,
                'plain_text_key',
            );
            if (action === 'rotate' && secret !== null) {
                show(secret, 'rotated');
            }

            return rest;
        },
        successMessage: ({ action }) => t(`page.api_keys.${action}_done`),
        errorMessage: t('page.api_keys.action_failed'),
        onSuccess: () => setPending(null),
    });

    const columns = useMemo(
        () => apiKeyColumns({ companyNames }),
        [companyNames],
    );

    const extraHandlers = useMemo<ApiKeyExtraActionHandlers>(
        () => ({
            canRotate: can('api_key.rotate'),
            canRevoke: can('api_key.revoke'),
            onRotate: (item) => setPending({ action: 'rotate', item }),
            onRevoke: (item) => setPending({ action: 'revoke', item }),
            onUsage: setUsageKey,
        }),
        [can],
    );

    const dialogConfig: StatusActionConfig<KeyAction> | undefined = pending
        ? {
              action: pending.action,
              label: t(`page.api_keys.${pending.action}`),
              title: t(`page.api_keys.${pending.action}_title`),
              description: t(`page.api_keys.${pending.action}_description`, {
                  name: pending.item.name,
              }),
              confirmLabel: t(`page.api_keys.${pending.action}_confirm`),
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
                    { title: pageTitle, href: '/admin/api-keys' },
                ]}
            >
                <div className="flex w-full flex-col gap-3 overflow-x-auto p-4 max-md:gap-0.5 max-md:px-2 max-md:py-1">
                    <PageHeader
                        title={pageTitle}
                        description={t('page.api_keys.description')}
                    />
                    <AdminCrudTable<ApiKey, ApiKeyFormData>
                        crud={crud}
                        columns={columns}
                        entityName={pageTitle}
                        searchPlaceholder={{
                            key: 'page.api_keys.search_placeholder',
                            fallback: 'Search API key name...',
                        }}
                        onAdd={
                            can('api_key.create') ? crud.handleAdd : undefined
                        }
                        onEdit={crud.handleEdit}
                        onDelete={crud.handleDelete}
                        canEdit={() => can('api_key.edit')}
                        canDelete={() => can('api_key.delete')}
                        getExtraActionItems={(item) =>
                            apiKeyExtraActions(item, extraHandlers, t)
                        }
                    />
                </div>
            </AppLayout>

            <ApiKeyForm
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
                        ? 'page.api_keys.reveal_title_rotated'
                        : 'page.api_keys.reveal_title_created',
                )}
                description={t('page.api_keys.reveal_description')}
                warning={t('page.api_keys.reveal_warning')}
                copyLabel={t('page.webhooks_api.copy')}
                copiedMessage={t('page.webhooks_api.copied')}
                copyFailedMessage={t('page.webhooks_api.copy_failed')}
                closeLabel={t('page.webhooks_api.reveal_close')}
                testIdPrefix="api-key-secret"
                onClose={() => {
                    clear();
                    submit.reset();
                    keyAction.reset();
                }}
            />

            <ApiKeyUsageDrawer
                apiKey={usageKey}
                onClose={() => setUsageKey(null)}
            />

            <StatusActionDialog<KeyAction>
                config={dialogConfig}
                processing={keyAction.isPending}
                processingLabel={t('common.processing')}
                onConfirm={() => pending && keyAction.mutate(pending)}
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
