import { assetColumns } from '@/components/assets/AssetColumns';
import { createAssetFilterFields } from '@/components/assets/AssetFilters';
import { AssetForm } from '@/components/assets/AssetForm';
import { AssetViewModal } from '@/components/assets/AssetViewModal';
import { type Asset } from '@/types/asset';
import { createComplexEntityConfig } from './shared';

export const assetConfig = createComplexEntityConfig<Asset>({
    entityName: 'Asset',
    entityNameKey: 'menu.asset',
    entityNamePlural: 'Assets',
    description:
        'Fixed asset register with cost, depreciation, and assignment.',
    titleKey: 'page.assets.title',
    descriptionKey: 'page.assets.description',
    apiEndpoint: '/api/assets',
    exportEndpoint: '/api/assets/export',
    queryKey: ['assets'],
    identifierKey: 'ulid',
    breadcrumbs: [
        {
            title: 'Assets',
            titleKey: 'page.assets.title',
            href: '/assets',
        },
    ],
    initialFilters: {
        search: '',
        asset_category_id: '',
        asset_location_id: '',
        department_id: '',
        employee_id: '',
        supplier_id: '',
        branch_id: '',
        status: '',
        condition: '',
    },
    columns: assetColumns,
    filterFields: createAssetFilterFields(),
    formComponent: AssetForm,
    formType: 'complex',
    entityNameForSearch: 'asset',
    viewModalComponent: AssetViewModal,
    getDeleteMessage: (item: { name?: string; asset_code?: string }) =>
        `This action cannot be undone. This will permanently delete asset ${item.asset_code} (${item.name}).`,
    permissionPrefix: 'asset',
});
