import { BranchForm } from '@/components/branches/BranchForm';
import { createSimpleEntityFilterFields } from '@/components/common/filters';
import { type Branch } from '@/types/branch';
import { createSimpleEntityColumns } from '@/utils/columns';
import {
    createComplexEntityConfig,
    createGenericDeleteMessage,
    createSimpleEntityViewModal,
} from './shared';

export const branchConfig = createComplexEntityConfig<Branch>({
    entityName: 'Branch',
    entityNameKey: 'menu.branch',
    entityNamePlural: 'Branches',
    description: 'Company branches used across transactions and reports.',
    titleKey: 'page.branches.title',
    descriptionKey: 'page.branches.description',
    apiEndpoint: '/api/branches',
    exportEndpoint: '/api/branches/export',
    queryKey: ['branches'],
    breadcrumbs: [
        {
            title: 'Branches',
            titleKey: 'page.branches.title',
            href: '/branches',
        },
    ],
    initialFilters: { search: '' },
    columns: createSimpleEntityColumns<Branch>(),
    filterFields: createSimpleEntityFilterFields({
        key: 'page.branches.search_placeholder',
        fallback: 'Search branches...',
    }),
    formComponent: BranchForm,
    formType: 'complex',
    entityNameForSearch: 'branch',
    permissionPrefix: 'branch',
    viewModalComponent: createSimpleEntityViewModal('Branch'),
    getDeleteMessage: createGenericDeleteMessage('Branch'),
    identifierKey: 'ulid',
});
