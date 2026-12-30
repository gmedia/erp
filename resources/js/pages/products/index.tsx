'use client';

import { createEntityCrudPage } from '@/components/common/EntityCrudPage';
import ImportDialog from '@/components/common/ImportDialog';
import {
    ProductVariantMenuItem,
    ProductVariantProvider,
} from '@/components/products/ProductVariantContext';
import { useTranslation } from '@/contexts/i18n-context';
import { type Product } from '@/types/entity';
import { productConfig } from '@/utils/entity-configs/product';
import { useQueryClient } from '@tanstack/react-query';

function ProductImportAction() {
    const { t } = useTranslation();
    const queryClient = useQueryClient();

    return (
        <ImportDialog
            permission="product.create"
            title={t('page.products.import_title')}
            importRoute="/api/products/import"
            template={{
                route: '/api/products/import/template',
                filename: 'products-import-template.xlsx',
            }}
            onSuccess={() =>
                void queryClient.invalidateQueries({ queryKey: ['products'] })
            }
        />
    );
}

const ProductsPage = createEntityCrudPage({
    ...productConfig,
    toolbarActions: <ProductImportAction />,
    getExtraActionItems: (product: Product) => [
        <ProductVariantMenuItem key="variants" product={product} />,
    ],
});

export default function Page() {
    return (
        <ProductVariantProvider>
            <ProductsPage />
        </ProductVariantProvider>
    );
}
