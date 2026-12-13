import { coaVersionColumns } from '@/components/coa-versions/CoaVersionColumns';
import { createCoaVersionFilterFields } from '@/components/coa-versions/CoaVersionFilters';
import { CoaVersionForm } from '@/components/coa-versions/CoaVersionForm';
import { CoaVersionViewModal } from '@/components/coa-versions/CoaVersionViewModal';
import { type CoaVersion } from '@/types/coa-version';
import {
    createComplexEntityConfig,
    createGenericDeleteMessage,
} from './shared';

export const coaVersionConfig = createComplexEntityConfig<CoaVersion>({
    entityName: 'COA Version',
    entityNameKey: 'menu.coa_version',
    entityNamePlural: 'COA Versions',
    description: 'Chart of accounts versions per fiscal year.',
    apiEndpoint: '/api/coa-versions',
    permissionPrefix: 'coa_version',
    exportEndpoint: '/api/coa-versions/export',
    queryKey: ['coa-versions'],
    identifierKey: 'ulid',
    titleKey: 'page.coa_versions.title',
    descriptionKey: 'page.coa_versions.description',
    breadcrumbs: [
        {
            title: 'COA Versions',
            titleKey: 'page.coa_versions.title',
            href: '/coa-versions',
        },
    ],
    initialFilters: { search: '', status: '', fiscal_year_id: '' },
    columns: coaVersionColumns,
    filterFields: createCoaVersionFilterFields(),
    formComponent: CoaVersionForm,
    formType: 'complex',
    entityNameForSearch: 'coa version',
    viewModalComponent: CoaVersionViewModal,
    getDeleteMessage: createGenericDeleteMessage('COA Version'),
});
