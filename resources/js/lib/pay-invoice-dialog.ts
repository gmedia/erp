import type { CustomerInvoice } from '@/types/customer-invoice';

/**
 * Kanal permintaan dialog bayar faktur. Menu `...` desktop dan kartu mobile sama-sama hanya
 * memicu kanal ini, sementara satu host dialog dipasang di halaman Faktur Pelanggan supaya
 * dialog tidak ikut ter-unmount saat dropdown menu tertutup.
 */
type Listener = (invoice: CustomerInvoice) => void;

let listener: Listener | null = null;

export function registerPayInvoiceListener(next: Listener): () => void {
    listener = next;

    return () => {
        if (listener === next) {
            listener = null;
        }
    };
}

export function openPayInvoiceDialog(invoice: CustomerInvoice): void {
    listener?.(invoice);
}
