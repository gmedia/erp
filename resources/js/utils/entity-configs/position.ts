import { createSimpleEntityConfig } from './shared';

export const positionConfig = createSimpleEntityConfig({
    entityName: 'Position',
    entityNameKey: 'menu.position',
    entityNamePlural: 'Positions',
    description: 'Job titles assignable to employees.',
    titleKey: 'page.positions.title',
    descriptionKey: 'page.positions.description',
    apiBase: 'positions',
    filterPlaceholder: {
        key: 'page.positions.search_placeholder',
        fallback: 'Search positions...',
    },
    permissionPrefix: 'position',
    defaultSorting: [{ id: 'created_at', desc: true }],
    formKey: 'positions',
    identifierKey: 'ulid',
});
