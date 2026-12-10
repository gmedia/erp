'use client';

import { canPayInvoice } from '@/components/payments/PayInvoiceDialog';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import { openPayInvoiceDialog } from '@/lib/pay-invoice-dialog';
import { type CustomerInvoice } from '@/types/customer-invoice';

/**
 * Item menu "Bayar online". Dipakai desktop (kolom aksi baris) dan kartu mobile
 * (`getExtraActionItems`) agar menu `...` kedua tampilan identik (checklist 11f).
 * Dialognya dipasang sekali oleh `PayInvoiceDialogHost` di halaman Faktur Pelanggan.
 */
export function CustomerInvoicePayAction({
    item,
}: Readonly<{ item: CustomerInvoice }>) {
    const { t } = useTranslation();
    const { can } = usePermissions();

    if (!can('payment_intent.create') || !canPayInvoice(item)) {
        return null;
    }

    return (
        <DropdownMenuItem
            data-testid="customer-invoice-pay-online"
            onSelect={() => openPayInvoiceDialog(item)}
        >
            {t('page.pay_invoice.row_action')}
        </DropdownMenuItem>
    );
}
