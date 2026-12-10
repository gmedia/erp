'use client';

import { PayInvoiceDialog } from '@/components/payments/PayInvoiceDialog';
import { registerPayInvoiceListener } from '@/lib/pay-invoice-dialog';
import { type CustomerInvoice } from '@/types/customer-invoice';
import { useEffect, useState } from 'react';

/** Satu host dialog bayar faktur untuk aksi desktop maupun kartu mobile. */
export function PayInvoiceDialogHost() {
    const [invoice, setInvoice] = useState<CustomerInvoice | null>(null);

    useEffect(() => registerPayInvoiceListener(setInvoice), []);

    return (
        <PayInvoiceDialog
            open={invoice !== null}
            invoice={invoice}
            onClose={() => setInvoice(null)}
        />
    );
}
