'use client';

import { createEntityCrudPage } from '@/components/common/EntityCrudPage';
import ImportDialog from '@/components/common/ImportDialog';
import { useTranslation } from '@/contexts/i18n-context';
import { supplierConfig } from '@/utils/entity-configs/supplier';

function SupplierImportAction() {
    const { t } = useTranslation();

    return (
        <ImportDialog
            permission="supplier.create"
            title={t('page.suppliers.import_title')}
            importRoute="/api/suppliers/import"
            templateHeaders={[
                'name',
                'email',
                'phone',
                'address',
                'branch',
                'category',
                'status',
            ]}
        />
    );
}

const config = {
    ...supplierConfig,
    toolbarActions: <SupplierImportAction />,
};

export default createEntityCrudPage(config);
