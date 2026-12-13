import { createComplexEntityConfig } from './shared';

import { assetStocktakeColumns } from '@/components/asset-stocktakes/AssetStocktakeColumns';
import { createAssetStocktakeFilterFields } from '@/components/asset-stocktakes/AssetStocktakeFilters';
import { AssetStocktakeForm } from '@/components/asset-stocktakes/AssetStocktakeForm';
import { AssetStocktakeViewModal } from '@/components/asset-stocktakes/AssetStocktakeViewModal';
import { type AssetStocktake } from '@/types/asset-stocktake';

export const assetStocktakeConfig = createComplexEntityConfig<AssetStocktake>({
    entityName: 'Asset Stocktake',
    entityNameKey: 'menu.asset_stocktake',
    entityNamePlural: 'Asset Stocktakes',
    description: 'Physical verification of fixed assets per branch.',
    titleKey: 'page.asset_stocktakes.title',
    descriptionKey: 'page.asset_stocktakes.description',
    apiEndpoint: '/api/asset-stocktakes',
    exportEndpoint: '/api/asset-stocktakes/export',
    queryKey: ['asset-stocktakes'],
    identifierKey: 'ulid',
    breadcrumbs: [
        {
            title: 'Asset Stocktakes',
            titleKey: 'page.asset_stocktakes.title',
            href: '/asset-stocktakes',
        },
    ],
    initialFilters: {
        search: '',
        branch_id: '',
        status: '',
        planned_at_from: '',
        planned_at_to: '',
    },
    columns: assetStocktakeColumns,
    filterFields: createAssetStocktakeFilterFields(),
    formComponent: AssetStocktakeForm,
    formType: 'complex',
    entityNameForSearch: 'stocktake',
    viewModalComponent: AssetStocktakeViewModal,
    getDeleteMessage: (item: { reference?: string }) =>
        `This action cannot be undone. This will permanently delete stocktake ${item.reference}.`,
    permissionPrefix: 'asset_stocktake',
});
