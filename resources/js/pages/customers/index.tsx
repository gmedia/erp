'use client';

import { createEntityCrudPage } from '@/components/common/EntityCrudPage';
import ImportDialog from '@/components/common/ImportDialog';
import { useTranslation } from '@/contexts/i18n-context';
import { customerConfig } from '@/utils/entity-configs/customer';
import { useQueryClient } from '@tanstack/react-query';

function CustomerImportAction() {
    const { t } = useTranslation();
    const queryClient = useQueryClient();

    return (
        <ImportDialog
            permission="customer.create"
            title={t('page.customers.import_title')}
            importRoute="/api/customers/import"
            template={{
                route: '/api/customers/import/template',
                filename: 'customers-import-template.xlsx',
            }}
            onSuccess={() =>
                void queryClient.invalidateQueries({ queryKey: ['customers'] })
            }
        />
    );
}

const config = {
    ...customerConfig,
    toolbarActions: <CustomerImportAction />,
};

export default createEntityCrudPage(config);
