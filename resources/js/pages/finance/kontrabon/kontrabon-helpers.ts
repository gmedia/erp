import type { FinanceDirection } from '@/components/finance/useEligibleDocuments';

export const KONTRABON_ENDPOINT = '/api/kontrabons';
export const KONTRABON_QUERY_KEY = ['kontrabons'];

export const KONTRABON_STATUSES = [
    'draft',
    'submitted',
    'acknowledged',
    'completed',
    'cancelled',
] as const;

export type KontrabonStatus = (typeof KONTRABON_STATUSES)[number];

export interface KontrabonItemDocument {
    id: number;
    customer_invoice_id: number | null;
    supplier_bill_id: number | null;
    document_type: 'customer_invoice' | 'supplier_bill' | null;
    document_ulid: string | null;
    document_number: string | null;
    due_date: string | null;
    original_due_date: string | null;
    status: string | null;
    amount_due: string | null;
    grand_total: string | null;
    currency: string | null;
    exchange_rate: string | null;
}

export interface Kontrabon {
    id: number;
    ulid: string;
    kontrabon_number: string;
    company_id: number;
    branch_id: number;
    type: FinanceDirection;
    status: KontrabonStatus;
    customer_id: number | null;
    supplier_id: number | null;
    receipt_date: string | null;
    agreed_due_date: string | null;
    recipient_name: string | null;
    reference_number: string | null;
    notes: string | null;
    created_by: number | null;
    acknowledged_by: number | null;
    cancelled_by: number | null;
    submitted_at: string | null;
    acknowledged_at: string | null;
    completed_at: string | null;
    cancelled_at: string | null;
    company: { id: number; name: string } | null;
    branch: { id: number; name: string } | null;
    customer: { id: number; name: string } | null;
    supplier: { id: number; name: string } | null;
    items: KontrabonItemDocument[];
    items_count?: number;
    created_at: string | null;
    updated_at: string | null;
}

export function kontrabonCounterparty(item: Kontrabon): string {
    return item.customer?.name ?? item.supplier?.name ?? '-';
}

export function kontrabonTotalAmount(item: Kontrabon): number {
    return item.items.reduce(
        (total, row) => total + Number(row.grand_total ?? row.amount_due ?? 0),
        0,
    );
}

export function kontrabonDocumentDate(item: Kontrabon): string | null {
    if (item.receipt_date) {
        return item.receipt_date;
    }

    return item.created_at ? item.created_at.slice(0, 10) : null;
}
