import { createComplexEntityConfig } from './shared';

import { assetLocationColumns } from '@/components/asset-locations/AssetLocationColumns';
import { createAssetLocationFilterFields } from '@/components/asset-locations/AssetLocationFilters';
import { AssetLocationForm } from '@/components/asset-locations/AssetLocationForm';
import { AssetLocationViewModal } from '@/components/asset-locations/AssetLocationViewModal';
import { type AssetLocation } from '@/types/asset-location';

export const assetLocationConfig = createComplexEntityConfig<AssetLocation>({
    entityName: 'Asset Location',
    entityNameKey: 'menu.asset_location',
    entityNamePlural: 'Asset Locations',
    description: 'Physical locations within branches for asset placement.',
    titleKey: 'page.asset_locations.title',
    descriptionKey: 'page.asset_locations.description',
    apiEndpoint: '/api/asset-locations',
    exportEndpoint: '/api/asset-locations/export',
    queryKey: ['asset-locations'],
    identifierKey: 'ulid',
    breadcrumbs: [
        {
            title: 'Asset Locations',
            titleKey: 'page.asset_locations.title',
            href: '/asset-locations',
        },
    ],
    initialFilters: { search: '', branch_id: '', parent_id: '' },
    columns: assetLocationColumns,
    filterFields: createAssetLocationFilterFields(),
    formComponent: AssetLocationForm,
    formType: 'complex',
    entityNameForSearch: 'asset location',
    viewModalComponent: AssetLocationViewModal,
    getDeleteMessage: (item: { name?: string }) =>
        `This action cannot be undone. This will permanently delete ${item.name || 'this asset location'}.`,
    permissionPrefix: 'asset_location',
});
