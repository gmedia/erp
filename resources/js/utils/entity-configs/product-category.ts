import { createSimpleEntityFilterFields } from '@/components/common/filters';
import {
    productCategoryColumns,
    type ProductCategory,
} from '@/components/product-categories/ProductCategoryColumns';
import { ProductCategoryForm } from '@/components/product-categories/ProductCategoryForm';
import { ProductCategoryViewModal } from '@/components/product-categories/ProductCategoryViewModal';
import {
    createComplexEntityConfig,
    createGenericDeleteMessage,
} from './shared';

export const productCategoryConfig = createComplexEntityConfig<ProductCategory>(
    {
        entityName: 'Product Category',
        entityNameKey: 'menu.product_category',
        entityNamePlural: 'Product Categories',
        description: 'Categories used to classify products and materials.',
        titleKey: 'page.product_categories.title',
        descriptionKey: 'page.product_categories.description',
        apiEndpoint: '/api/product-categories',
        exportEndpoint: '/api/product-categories/export',
        queryKey: ['product-categories'],
        identifierKey: 'ulid',
        breadcrumbs: [
            {
                title: 'Product Categories',
                titleKey: 'page.product_categories.title',
                href: '/product-categories',
            },
        ],
        initialFilters: { search: '' },
        columns: productCategoryColumns,
        filterFields: createSimpleEntityFilterFields({
            key: 'page.product_categories.search_placeholder',
            fallback: 'Search product categories...',
        }),
        formComponent: ProductCategoryForm,
        formType: 'complex',
        entityNameForSearch: 'product category',
        permissionPrefix: 'product_category',
        viewModalComponent: ProductCategoryViewModal,
        getDeleteMessage: createGenericDeleteMessage('Product Category'),
    },
);
