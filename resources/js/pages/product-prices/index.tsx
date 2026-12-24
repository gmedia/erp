'use client';

import { createEntityCrudPage } from '@/components/common/EntityCrudPage';
import ImportDialog from '@/components/common/ImportDialog';
import { useTranslation } from '@/contexts/i18n-context';
import { productPriceConfig } from '@/utils/entity-configs/product-price';
import { useQueryClient } from '@tanstack/react-query';

function ProductPriceImportAction() {
    const { t } = useTranslation();
    const queryClient = useQueryClient();

    return (
        <ImportDialog
            permission="product_price.create"
            title={t('page.product_prices.import_title')}
            importRoute="/api/product-prices/import"
            template={{
                route: '/api/product-prices/import/template',
                filename: 'product-prices-import-template.xlsx',
            }}
            onSuccess={() =>
                void queryClient.invalidateQueries({
                    queryKey: productPriceConfig.queryKey,
                })
            }
        />
    );
}

export default createEntityCrudPage({
    ...productPriceConfig,
    toolbarActions: <ProductPriceImportAction />,
});
