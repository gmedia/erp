import { customerInvoiceColumns } from '@/components/customer-invoices/CustomerInvoiceColumns';
import { createCustomerInvoiceFilterFields } from '@/components/customer-invoices/CustomerInvoiceFilters';
import { CustomerInvoiceForm } from '@/components/customer-invoices/CustomerInvoiceForm';
import { CustomerInvoicePayAction } from '@/components/customer-invoices/CustomerInvoicePayAction';
import { CustomerInvoiceViewModal } from '@/components/customer-invoices/CustomerInvoiceViewModal';
import { canPayInvoice } from '@/components/payments/PayInvoiceDialog';
import { type CustomerInvoice } from '@/types/customer-invoice';
import * as React from 'react';
import { createComplexEntityConfig } from './shared';

export const customerInvoiceConfig = createComplexEntityConfig<CustomerInvoice>(
    {
        entityName: 'Customer Invoice',
        entityNameKey: 'crud_entity.customer_invoice',
        entityNamePlural: 'Customer Invoices',
        description: 'Customer invoices that create accounts receivable.',
        apiEndpoint: '/api/customer-invoices',
        exportEndpoint: '/api/customer-invoices/export',
        queryKey: ['customer-invoices'],
        identifierKey: 'ulid',
        titleKey: 'menu.customer_invoice',
        descriptionKey: 'page.customer_invoices.description',
        breadcrumbs: [
            {
                title: 'Customer Invoices',
                titleKey: 'menu.customer_invoice',
                href: '/customer-invoices',
            },
        ],
        initialFilters: {
            search: '',
            customer_id: '',
            branch_id: '',
            status: '',
            currency: '',
            invoice_date_from: '',
            invoice_date_to: '',
            due_date_from: '',
            due_date_to: '',
        },
        columns: customerInvoiceColumns,
        defaultColumnVisibility: {
            branch: false,
            currency: false,
            invoice_date: false,
        },
        filterFields: createCustomerInvoiceFilterFields(),
        formComponent: CustomerInvoiceForm,
        formType: 'complex',
        entityNameForSearch: 'customer invoice',
        viewModalComponent: CustomerInvoiceViewModal,
        // Menu `...` kartu mobile 1:1 dengan desktop: aksi bayar online ikut di sini (checklist 11f).
        // Guard `canPayInvoice` mencegah menu aksi kosong pada faktur lunas/draf/non-IDR.
        getExtraActionItems: (item: CustomerInvoice) =>
            canPayInvoice(item)
                ? [
                      React.createElement(CustomerInvoicePayAction, {
                          key: 'pay-online',
                          item,
                      }),
                  ]
                : [],
        getDeleteMessage: (item: { invoice_number?: string | null }) =>
            `This action cannot be undone. This will permanently delete invoice ${item.invoice_number}.`,
        permissionPrefix: 'customer_invoice',
    },
);
