import { createSimpleEntityFilterFields } from '@/components/common/filters';
import { unitColumns, type Unit } from '@/components/units/UnitColumns';
import { UnitForm } from '@/components/units/UnitForm';
import { UnitViewModal } from '@/components/units/UnitViewModal';
import {
    createComplexEntityConfig,
    createGenericDeleteMessage,
} from './shared';

export const unitConfig = createComplexEntityConfig<Unit>({
    entityName: 'Unit',
    entityNameKey: 'menu.unit',
    entityNamePlural: 'Units',
    description: 'Units of measure used by products and transactions.',
    titleKey: 'page.units.title',
    descriptionKey: 'page.units.description',
    apiEndpoint: '/api/units',
    exportEndpoint: '/api/units/export',
    queryKey: ['units'],
    identifierKey: 'ulid',
    breadcrumbs: [
        { title: 'Units', titleKey: 'page.units.title', href: '/units' },
    ],
    initialFilters: { search: '' },
    columns: unitColumns,
    filterFields: createSimpleEntityFilterFields({
        key: 'page.units.search_placeholder',
        fallback: 'Search units...',
    }),
    formComponent: UnitForm,
    formType: 'complex',
    entityNameForSearch: 'unit',
    permissionPrefix: 'unit',
    viewModalComponent: UnitViewModal,
    getDeleteMessage: createGenericDeleteMessage('Unit'),
});
