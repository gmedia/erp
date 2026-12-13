import { assetMovementColumns } from '@/components/asset-movements/AssetMovementColumns';
import { createAssetMovementFilterFields } from '@/components/asset-movements/AssetMovementFilters';
import { AssetMovementForm } from '@/components/asset-movements/AssetMovementForm';
import { AssetMovementViewModal } from '@/components/asset-movements/AssetMovementViewModal';
import { createComplexEntityConfig } from './shared';

export const assetMovementConfig = createComplexEntityConfig({
    entityName: 'Asset Movement',
    entityNameKey: 'menu.asset_movement',
    entityNamePlural: 'Asset Movements',
    description: 'Transfer and assignment history of fixed assets.',
    titleKey: 'page.asset_movements.title',
    descriptionKey: 'page.asset_movements.description',
    apiEndpoint: '/api/asset-movements',
    exportEndpoint: '/api/asset-movements/export',
    queryKey: ['asset-movements'],
    identifierKey: 'ulid',
    breadcrumbs: [
        {
            title: 'Asset Movements',
            titleKey: 'page.asset_movements.title',
            href: '/asset-movements',
        },
    ],
    initialFilters: {
        search: '',
        asset_id: '',
        movement_type: '',
    },
    columns: assetMovementColumns,
    filterFields: createAssetMovementFilterFields(),
    formComponent: AssetMovementForm,
    formType: 'complex',
    entityNameForSearch: 'movement',
    viewModalComponent: AssetMovementViewModal,
    getDeleteMessage: () =>
        'This action cannot be undone. This will permanently delete this movement record.',
    permissionPrefix: 'asset_movement',
});
