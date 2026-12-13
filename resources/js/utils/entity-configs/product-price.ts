import {
    productPriceColumns,
    type ProductPrice,
} from '@/components/product-prices/ProductPriceColumns';
import { createProductPriceFilterFields } from '@/components/product-prices/ProductPriceFilters';
import { ProductPriceFormDialog } from '@/components/product-prices/ProductPriceFormDialog';
import { createComplexEntityConfig } from './shared';

export const productPriceConfig = createComplexEntityConfig<ProductPrice>({
    entityName: 'Product Price',
    entityNameKey: 'menu.product_price',
    entityNamePlural: 'Product Prices',
    description:
        'Price rules per product, customer category, branch, and minimum quantity.',
    apiEndpoint: '/api/product-prices',
    exportEndpoint: '',
    queryKey: ['product-prices'],
    identifierKey: 'ulid',
    titleKey: 'page.product_prices.title',
    descriptionKey: 'page.product_prices.description',
    breadcrumbs: [
        {
            title: 'Product Prices',
            titleKey: 'page.product_prices.title',
            href: '/product-prices',
        },
    ],
    initialFilters: { search: '' },
    columns: productPriceColumns,
    filterFields: createProductPriceFilterFields(),
    formComponent: ProductPriceFormDialog,
    formType: 'complex',
    entityNameForSearch: 'product price',
    permissionPrefix: 'product_price',
    getDeleteMessage: (item: ProductPrice) =>
        `This action cannot be undone. This will permanently delete the price of ${item.product?.name ?? 'this product'}.`,
});
