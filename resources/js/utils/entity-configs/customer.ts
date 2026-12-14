import { customerColumns } from '@/components/customers/CustomerColumns';
import { createCustomerFilterFields } from '@/components/customers/CustomerFilters';
import { CustomerForm } from '@/components/customers/CustomerForm';
import { CustomerViewModal } from '@/components/customers/CustomerViewModal';
import { createComplexEntityConfig } from './shared';

// Configuration for complex entities (customers) - using factory for consistency
export const customerConfig = createComplexEntityConfig({
    entityName: 'Customer',
    entityNameKey: 'menu.customer',
    entityNamePlural: 'Customers',
    description: 'Customer master data with billing and contact details.',
    titleKey: 'page.customers.title',
    descriptionKey: 'page.customers.description',
    apiEndpoint: '/api/customers',
    exportEndpoint: '/api/customers/export',
    queryKey: ['customers'],
    identifierKey: 'ulid',
    breadcrumbs: [
        {
            title: 'Customers',
            titleKey: 'page.customers.title',
            href: '/customers',
        },
    ],
    initialFilters: {
        search: '',
        branch_id: '',
        category_id: '',
        status: '',
    },
    columns: customerColumns,
    filterFields: createCustomerFilterFields(),
    formComponent: CustomerForm,
    formType: 'complex',
    entityNameForSearch: 'customer',
    customFieldsEntity: 'customers',
    permissionPrefix: 'customer',
    viewModalComponent: CustomerViewModal,
    getDeleteMessage: (customer: { name?: string }) =>
        `This action cannot be undone. This will permanently delete ${customer.name}'s customer record.`,
});
