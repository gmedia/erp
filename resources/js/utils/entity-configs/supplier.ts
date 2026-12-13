import { supplierColumns } from '@/components/suppliers/SupplierColumns';
import { createSupplierFilterFields } from '@/components/suppliers/SupplierFilters';
import { SupplierForm } from '@/components/suppliers/SupplierForm';
import { SupplierViewModal } from '@/components/suppliers/SupplierViewModal';
import { createComplexEntityConfig } from './shared';

// Configuration for complexes entities (suppliers) - using factory for consistency
export const supplierConfig = createComplexEntityConfig({
    entityName: 'Supplier',
    entityNameKey: 'menu.supplier',
    entityNamePlural: 'Suppliers',
    description: 'Vendor master data used by purchasing and payables.',
    titleKey: 'page.suppliers.title',
    descriptionKey: 'page.suppliers.description',
    apiEndpoint: '/api/suppliers',
    exportEndpoint: '/api/suppliers/export',
    queryKey: ['suppliers'],
    identifierKey: 'ulid',
    breadcrumbs: [
        {
            title: 'Suppliers',
            titleKey: 'page.suppliers.title',
            href: '/suppliers',
        },
    ],
    initialFilters: {
        search: '',
        branch_id: '',
        category_id: '',
        status: '',
    },
    columns: supplierColumns,
    filterFields: createSupplierFilterFields(),
    formComponent: SupplierForm,
    formType: 'complex',
    entityNameForSearch: 'supplier',
    permissionPrefix: 'supplier',
    viewModalComponent: SupplierViewModal,
    getDeleteMessage: (supplier: { name?: string }) =>
        `This action cannot be undone. This will permanently delete ${supplier.name}'s supplier record.`,
});
