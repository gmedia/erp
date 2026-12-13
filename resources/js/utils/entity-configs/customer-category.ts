import { createSimpleEntityConfig } from './shared';

export const customerCategoryConfig = createSimpleEntityConfig({
    entityName: 'Customer Category',
    entityNameKey: 'menu.customer_category',
    entityNamePlural: 'Customer Categories',
    description: 'Categories used to group customers.',
    titleKey: 'page.customer_categories.title',
    descriptionKey: 'page.customer_categories.description',
    apiBase: 'customer-categories',
    filterPlaceholder: {
        key: 'page.customer_categories.search_placeholder',
        fallback: 'Search customer categories...',
    },
    permissionPrefix: 'customer_category',
    formKey: 'customer_categories',
    identifierKey: 'ulid',
});
