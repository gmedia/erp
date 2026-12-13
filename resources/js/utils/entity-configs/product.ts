import { productColumns } from '@/components/products/ProductColumns';
import { createProductFilterFields } from '@/components/products/ProductFilters';
import { ProductForm } from '@/components/products/ProductForm';
import { ProductViewModal } from '@/components/products/ProductViewModal';
import { createComplexEntityConfig } from './shared';

export const productConfig = createComplexEntityConfig({
    entityName: 'Product',
    entityNameKey: 'menu.product',
    entityNamePlural: 'Products',
    description:
        'Products, materials, and services with pricing and stock settings.',
    apiEndpoint: '/api/products',
    exportEndpoint: '/api/products/export',
    queryKey: ['products'],
    identifierKey: 'ulid',
    titleKey: 'page.products.title',
    descriptionKey: 'page.products.description',
    breadcrumbs: [
        {
            title: 'Products',
            titleKey: 'page.products.title',
            href: '/products',
        },
    ],
    initialFilters: {
        search: '',
        product_category_id: '',
        unit_id: '',
        branch_id: '',
        type: '',
        status: '',
    },
    columns: productColumns,
    filterFields: createProductFilterFields(),
    formComponent: ProductForm,
    formType: 'complex',
    entityNameForSearch: 'product',
    permissionPrefix: 'product',
    viewModalComponent: ProductViewModal,
    getDeleteMessage: (product: { name?: string }) =>
        `This action cannot be undone. This will permanently delete ${product.name}'s product record.`,
});
