import { accountMappingColumns } from '@/components/account-mappings/AccountMappingColumns';
import { createAccountMappingFilterFields } from '@/components/account-mappings/AccountMappingFilters';
import { AccountMappingForm } from '@/components/account-mappings/AccountMappingForm';
import { AccountMappingViewModal } from '@/components/account-mappings/AccountMappingViewModal';
import { type AccountMapping } from '@/types/account-mapping';
import { createComplexEntityConfig } from './shared';

export const accountMappingConfig = createComplexEntityConfig<AccountMapping>({
    entityName: 'Account Mapping',
    entityNameKey: 'crud_entity.account_mapping',
    entityNamePlural: 'Account Mappings',
    description:
        'Pemetaan akun antarversi COA (rename, merge, split) untuk migrasi saldo dan referensi.',
    apiEndpoint: '/api/account-mappings',
    permissionPrefix: 'account_mapping',
    exportEndpoint: '/api/account-mappings/export',
    queryKey: ['account-mappings'],
    identifierKey: 'ulid',
    titleKey: 'menu.account_mapping',
    descriptionKey: 'page.account_mappings.description',
    breadcrumbs: [
        {
            title: 'Account Mappings',
            titleKey: 'menu.account_mapping',
            href: '/account-mappings',
        },
    ],
    initialFilters: {
        search: '',
        type: '',
        source_coa_version_id: '',
        target_coa_version_id: '',
    },
    columns: accountMappingColumns,
    defaultColumnVisibility: {
        source_account_id: false,
        target_account_id: false,
        created_at: false,
    },
    filterFields: createAccountMappingFilterFields(),
    formComponent: AccountMappingForm,
    formType: 'complex',
    entityNameForSearch: 'account mapping',
    viewModalComponent: AccountMappingViewModal,
    getDeleteMessage: () =>
        'This action cannot be undone. This will permanently delete this account mapping.',
});
