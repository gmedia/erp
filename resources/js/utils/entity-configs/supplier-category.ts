import { createSimpleEntityConfig } from './shared';

export const supplierCategoryConfig = createSimpleEntityConfig({
    entityName: 'Supplier Category',
    entityNameKey: 'menu.supplier_category',
    entityNamePlural: 'Supplier Categories',
    description: 'Categories used to group suppliers.',
    titleKey: 'page.supplier_categories.title',
    descriptionKey: 'page.supplier_categories.description',
    apiBase: 'supplier-categories',
    filterPlaceholder: {
        key: 'page.supplier_categories.search_placeholder',
        fallback: 'Search supplier categories...',
    },
    permissionPrefix: 'supplier_category',
    formKey: 'supplier_categories',
    identifierKey: 'ulid',
});
