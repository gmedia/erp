'use client';

import { useCustomFieldColumns } from '@/components/custom-fields/CustomFieldColumns';
import { CustomFieldForm } from '@/components/custom-fields/CustomFieldForm';
import { CustomFieldTransferActions } from '@/components/custom-fields/CustomFieldTransferActions';
import {
    CUSTOM_FIELD_QUERY_KEY,
    useCustomFieldMutations,
} from '@/components/custom-fields/useCustomFieldMutations';
import { TreasuryCrudDeleteDialog } from '@/components/treasury/TreasuryCrudDeleteDialog';
import { AdminCrudPage } from '@/components/webhooks-api/AdminCrudPage';
import { useTranslation } from '@/contexts/i18n-context';
import { useCrudPage } from '@/hooks/useCrudPage';
import type { CustomFieldDefinition } from '@/types/custom-field';

const ENDPOINT = '/api/custom-field-definitions';

export default function CustomFieldsSettingsPage() {
    const { t } = useTranslation();
    const pageTitle = t('page.custom_fields.title');

    const crud = useCrudPage<CustomFieldDefinition, unknown>({
        entityName: 'Custom Field',
        toastEntityName: pageTitle,
        apiEndpoint: ENDPOINT,
        queryKey: CUSTOM_FIELD_QUERY_KEY,
        identifierKey: 'ulid',
        initialFilters: { search: '' },
        getDeleteMessage: (item) =>
            t('page.custom_fields.delete_message', { name: item.label }),
    });

    const mutation = useCustomFieldMutations(() => crud.handleFormClose(false));
    const columns = useCustomFieldColumns();

    return (
        <>
            <AdminCrudPage<CustomFieldDefinition>
                crud={crud}
                columns={columns}
                pageTitle={pageTitle}
                description={t('page.custom_fields.description')}
                href="/settings/custom-fields"
                searchPlaceholder={{
                    key: 'page.custom_fields.search_placeholder',
                    fallback: 'Search custom field name or key...',
                }}
                permissions={{
                    create: 'custom_field.definition.create',
                    edit: 'custom_field.definition.edit',
                    delete: 'custom_field.definition.delete',
                }}
                getExtraActionItems={() => []}
                headerActions={<CustomFieldTransferActions />}
            />

            <CustomFieldForm
                open={crud.isFormOpen}
                onOpenChange={crud.handleFormClose}
                entity={crud.selectedItem}
                isLoading={mutation.isPending}
                onSubmit={(payload) =>
                    mutation.mutate({
                        ulid: crud.selectedItem?.ulid,
                        payload,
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
