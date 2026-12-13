import { warehouseColumns } from '@/components/warehouses/WarehouseColumns';
import { createWarehouseFilterFields } from '@/components/warehouses/WarehouseFilters';
import { WarehouseForm } from '@/components/warehouses/WarehouseForm';
import { WarehouseViewModal } from '@/components/warehouses/WarehouseViewModal';
import { type Warehouse } from '@/types/entity';
import { createComplexEntityConfig } from './shared';

export const warehouseConfig = createComplexEntityConfig<Warehouse>({
    entityName: 'Warehouse',
    entityNameKey: 'menu.warehouse',
    entityNamePlural: 'Warehouses',
    description: 'Storage locations that hold product stock.',
    apiEndpoint: '/api/warehouses',
    exportEndpoint: '/api/warehouses/export',
    queryKey: ['warehouses'],
    identifierKey: 'ulid',
    titleKey: 'page.warehouses.title',
    descriptionKey: 'page.warehouses.description',
    breadcrumbs: [
        {
            title: 'Warehouses',
            titleKey: 'page.warehouses.title',
            href: '/warehouses',
        },
    ],
    initialFilters: { search: '', branch_id: '' },
    columns: warehouseColumns,
    filterFields: createWarehouseFilterFields(),
    formComponent: WarehouseForm,
    formType: 'complex',
    entityNameForSearch: 'warehouse',
    permissionPrefix: 'warehouse',
    viewModalComponent: WarehouseViewModal,
    getDeleteMessage: (item: { name?: string; code?: string }) =>
        `This action cannot be undone. This will permanently delete warehouse ${item.code} (${item.name}).`,
});
