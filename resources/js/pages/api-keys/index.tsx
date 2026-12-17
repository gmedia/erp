'use client';

import {
    apiKeyColumns,
    apiKeyExtraActions,
    type ApiKeyExtraActionHandlers,
} from '@/components/api-keys/ApiKeyColumns';
import { ApiKeyForm } from '@/components/api-keys/ApiKeyForm';
import { ApiKeyUsageDrawer } from '@/components/api-keys/ApiKeyUsageDrawer';
import { OpenApiContractPanel } from '@/components/api-keys/OpenApiContractPanel';
import {
    StatusActionDialog,
    type StatusActionConfig,
} from '@/components/common/StatusActionDialog';
import { TreasuryCrudDeleteDialog } from '@/components/treasury/TreasuryCrudDeleteDialog';
import {
    AdminCrudPage,
    type AdminCrudExtraTab,
} from '@/components/webhooks-api/AdminCrudPage';
import { ResourceSecretRevealDialog } from '@/components/webhooks-api/ResourceSecretRevealDialog';
import { useCompanyNames } from '@/components/webhooks-api/useCompanyNames';
import {
    createSecretFormSubmit,
    splitSecret,
    useApiAction,
    useSecretReveal,
    useSecretSubmit,
} from '@/components/webhooks-api/useSecretMutations';
import { useTranslation } from '@/contexts/i18n-context';
import { useCrudPage } from '@/hooks/useCrudPage';
import { usePermissions } from '@/hooks/usePermissions';
import axios from '@/lib/axios';
import type { ApiKey, ApiKeyFormData, ApiKeyPayload } from '@/types/api-key';
import { useMemo, useState } from 'react';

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

    const extraTabs = useMemo<AdminCrudExtraTab[]>(
        () => [
            {
                value: 'openapi',
                label: t('page.api_keys.tab_openapi'),
                content: <OpenApiContractPanel />,
                testId: 'api-keys-tab-openapi',
            },
        ],
        [t],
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
            <AdminCrudPage<ApiKey, ApiKeyFormData>
                crud={crud}
                columns={columns}
                pageTitle={pageTitle}
                description={t('page.api_keys.description')}
                href="/admin/api-keys"
                searchPlaceholder={{
                    key: 'page.api_keys.search_placeholder',
                    fallback: 'Search API key name...',
                }}
                permissions={{
                    create: 'api_key.create',
                    edit: 'api_key.edit',
                    delete: 'api_key.delete',
                }}
                getExtraActionItems={(item) =>
                    apiKeyExtraActions(item, extraHandlers, t)
                }
                extraTabs={extraTabs}
                listTabLabel={t('page.api_keys.tab_keys')}
            />

            <ApiKeyForm
                open={crud.isFormOpen}
                onOpenChange={crud.handleFormClose}
                entity={crud.selectedItem}
                isLoading={submit.isPending}
                onSubmit={createSecretFormSubmit(
                    submit.mutate,
                    crud.selectedItem?.ulid,
                )}
            />

            <ResourceSecretRevealDialog
                reveal={reveal}
                i18nPrefix="page.api_keys"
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
