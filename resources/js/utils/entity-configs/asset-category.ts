import { assetCategoryColumns } from '@/components/asset-categories/AssetCategoryColumns';
import { AssetCategoryForm } from '@/components/asset-categories/AssetCategoryForm';
import { AssetCategoryViewModal } from '@/components/asset-categories/AssetCategoryViewModal';
import { createSimpleEntityFilterFields } from '@/components/common/filters';
import {
    createComplexEntityConfig,
    createGenericDeleteMessage,
} from './shared';

import { type AssetCategory } from '@/types/asset-category';

export const assetCategoryConfig = createComplexEntityConfig<AssetCategory>({
    entityName: 'Asset Category',
    entityNameKey: 'menu.asset_category',
    entityNamePlural: 'Asset Categories',
    description: 'Categories used to classify fixed assets.',
    titleKey: 'page.asset_categories.title',
    descriptionKey: 'page.asset_categories.description',
    apiEndpoint: '/api/asset-categories',
    exportEndpoint: '/api/asset-categories/export',
    queryKey: ['asset-categories'],
    identifierKey: 'ulid',
    breadcrumbs: [
        {
            title: 'Asset Categories',
            titleKey: 'page.asset_categories.title',
            href: '/asset-categories',
        },
    ],
    initialFilters: { search: '' },
    columns: assetCategoryColumns,
    filterFields: createSimpleEntityFilterFields({
        key: 'page.asset_categories.search_placeholder',
        fallback: 'Search asset categories...',
    }),
    formComponent: AssetCategoryForm,
    formType: 'complex',
    entityNameForSearch: 'asset category',
    permissionPrefix: 'asset_category',
    viewModalComponent: AssetCategoryViewModal,
    getDeleteMessage: createGenericDeleteMessage('Asset Category'),
});
