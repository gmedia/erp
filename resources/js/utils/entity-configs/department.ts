import { createSimpleEntityConfig } from './shared';

// Predefined configurations for simple entities
export const departmentConfig = createSimpleEntityConfig({
    entityName: 'Department',
    entityNameKey: 'menu.department',
    entityNamePlural: 'Departments',
    description: 'Organizational units used to group employees and assets.',
    titleKey: 'page.departments.title',
    descriptionKey: 'page.departments.description',
    breadcrumbTitleKey: 'page.departments.title',
    apiBase: 'departments',
    filterPlaceholder: {
        key: 'page.departments.search_placeholder',
        fallback: 'Search departments...',
    },
    permissionPrefix: 'department',
    formKey: 'departments',
    identifierKey: 'ulid',
});
