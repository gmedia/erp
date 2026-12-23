'use client';

import { createEntityCrudPage } from '@/components/common/EntityCrudPage';
import ImportDialog from '@/components/common/ImportDialog';
import { useTranslation } from '@/contexts/i18n-context';
import { assetConfig } from '@/utils/entity-configs/asset';

function AssetImportAction() {
    const { t } = useTranslation();

    return (
        <ImportDialog
            permission="asset.create"
            title={t('page.assets.import_title')}
            importRoute="/api/assets/import"
            templateHeaders={[
                'asset_code',
                'name',
                'asset_category',
                'asset_model',
                'branch',
                'location',
                'department',
                'employee',
                'supplier',
                'serial_number',
                'barcode',
                'purchase_date',
                'purchase_cost',
                'currency',
                'warranty_end_date',
                'status',
                'condition',
                'notes',
                'depreciation_method',
                'depreciation_start_date',
                'useful_life_months',
                'salvage_value',
                'depreciation_expense_account',
                'accumulated_depr_account',
            ]}
        />
    );
}

const config = {
    ...assetConfig,
    defaultColumnVisibility: {
        branch: false,
        department: false,
        supplier: false,
        location: false,
        purchase_date: false,
    },
    toolbarActions: <AssetImportAction />,
};

export default createEntityCrudPage(config);
