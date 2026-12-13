import { assetMaintenanceColumns } from '@/components/asset-maintenances/AssetMaintenanceColumns';
import { createAssetMaintenanceFilterFields } from '@/components/asset-maintenances/AssetMaintenanceFilters';
import { AssetMaintenanceForm } from '@/components/asset-maintenances/AssetMaintenanceForm';
import { AssetMaintenanceViewModal } from '@/components/asset-maintenances/AssetMaintenanceViewModal';
import { createComplexEntityConfig } from './shared';

import { type AssetMaintenance } from '@/types/asset-maintenance';

export const assetMaintenanceConfig =
    createComplexEntityConfig<AssetMaintenance>({
        entityName: 'Asset Maintenance',
        entityNameKey: 'menu.asset_maintenance',
        entityNamePlural: 'Asset Maintenances',
        description: 'Scheduled and performed maintenance for fixed assets.',
        titleKey: 'page.asset_maintenances.title',
        descriptionKey: 'page.asset_maintenances.description',
        apiEndpoint: '/api/asset-maintenances',
        exportEndpoint: '/api/asset-maintenances/export',
        queryKey: ['asset-maintenances'],
        identifierKey: 'ulid',
        breadcrumbs: [
            {
                title: 'Asset Maintenances',
                titleKey: 'page.asset_maintenances.title',
                href: '/asset-maintenances',
            },
        ],
        initialFilters: {
            search: '',
            asset_id: '',
            maintenance_type: '',
            status: '',
            supplier_id: '',
            scheduled_from: '',
            scheduled_to: '',
            performed_from: '',
            performed_to: '',
            cost_min: '',
            cost_max: '',
        },
        columns: assetMaintenanceColumns,
        filterFields: createAssetMaintenanceFilterFields(),
        formComponent: AssetMaintenanceForm,
        formType: 'complex',
        entityNameForSearch: 'maintenance',
        viewModalComponent: AssetMaintenanceViewModal,
        defaultColumnVisibility: {
            supplier: false,
            performed_at: false,
            maintenance_type: false,
        },
        getDeleteMessage: () =>
            'This action cannot be undone. This will permanently delete this maintenance record.',
        permissionPrefix: 'asset_maintenance',
    });
