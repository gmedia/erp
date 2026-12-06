import { type TaxInvoice, type TaxInvoiceStatus } from '@/types/tax';

const CANCELLABLE_STATUSES: readonly TaxInvoiceStatus[] = [
    'draft',
    'ready_to_export',
    'exported',
];

const REPLACEABLE_STATUSES: readonly TaxInvoiceStatus[] = [
    'draft',
    'ready_to_export',
    'exported',
    'reported',
];

const NOTA_RETUR_STATUSES: readonly TaxInvoiceStatus[] = [
    'ready_to_export',
    'exported',
    'reported',
];

export function canMarkTaxInvoiceReady(
    invoice: Pick<TaxInvoice, 'status'>,
): boolean {
    return invoice.status === 'draft';
}

export function canDeleteTaxInvoice(
    invoice: Pick<TaxInvoice, 'status'>,
): boolean {
    return invoice.status === 'draft';
}

export function canCancelTaxInvoice(
    invoice: Pick<TaxInvoice, 'status'>,
): boolean {
    return CANCELLABLE_STATUSES.includes(invoice.status);
}

export function canReplaceTaxInvoice(
    invoice: Pick<TaxInvoice, 'status' | 'document_kind'>,
): boolean {
    return (
        invoice.document_kind !== 'nota_retur' &&
        REPLACEABLE_STATUSES.includes(invoice.status)
    );
}

export function canCreateNotaRetur(
    invoice: Pick<TaxInvoice, 'status' | 'direction' | 'document_kind'>,
): boolean {
    return (
        invoice.direction === 'output' &&
        invoice.document_kind !== 'nota_retur' &&
        NOTA_RETUR_STATUSES.includes(invoice.status)
    );
}
