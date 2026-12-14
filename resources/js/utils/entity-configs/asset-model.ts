import { createComplexEntityConfig } from './shared';

import { assetModelColumns } from '@/components/asset-models/AssetModelColumns';
import { createAssetModelFilterFields } from '@/components/asset-models/AssetModelFilters';
import { AssetModelForm } from '@/components/asset-models/AssetModelForm';
import { AssetModelViewModal } from '@/components/asset-models/AssetModelViewModal';
import { type AssetModel } from '@/types/asset-model';

export const assetModelConfig = createComplexEntityConfig<AssetModel>({
    entityName: 'Asset Model',
    entityNameKey: 'menu.asset_model',
    entityNamePlural: 'Asset Models',
    description: 'Manufacturer models used as templates for assets.',
    titleKey: 'page.asset_models.title',
    descriptionKey: 'page.asset_models.description',
    apiEndpoint: '/api/asset-models',
    exportEndpoint: '/api/asset-models/export',
    queryKey: ['asset-models'],
    identifierKey: 'ulid',
    breadcrumbs: [
        {
            title: 'Asset Models',
            titleKey: 'page.asset_models.title',
            href: '/asset-models',
        },
    ],
    initialFilters: { search: '', asset_category_id: '' },
    columns: assetModelColumns,
    filterFields: createAssetModelFilterFields(),
    formComponent: AssetModelForm,
    formType: 'complex',
    entityNameForSearch: 'asset model',
    viewModalComponent: AssetModelViewModal,
    getDeleteMessage: (item: { model_name?: string }) =>
        `This action cannot be undone. This will permanently delete ${item.model_name || 'this asset model'}.`,
    permissionPrefix: 'asset_model',
});
