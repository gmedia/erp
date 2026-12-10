'use client';

import { createEntityCrudPage } from '@/components/common/EntityCrudPage';
import { PayInvoiceDialogHost } from '@/components/customer-invoices/PayInvoiceDialogHost';
import { customerInvoiceConfig } from '@/utils/entityConfigs';

const CustomerInvoicesCrudPage = createEntityCrudPage(customerInvoiceConfig);

export default function CustomerInvoicesPage() {
    return (
        <>
            <CustomerInvoicesCrudPage />
            <PayInvoiceDialogHost />
        </>
    );
}
