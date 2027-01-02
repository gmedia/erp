import type { DocumentAttachment } from './document-attachment';
import { BaseEntity, DocumentParty, SimpleEntity } from './entity';
import { type TaxRuleSummary } from './tax';

export type CustomerInvoiceStatus =
    | 'draft'
    | 'sent'
    | 'partially_paid'
    | 'paid'
    | 'overdue'
    | 'cancelled'
    | 'void';

export interface CustomerInvoiceItem {
    id: number;
    product: SimpleEntity | null;
    unit: SimpleEntity | null;
    account_id: number;
    account_name: string;
    description: string;
    quantity: string;
    unit_price: string;
    discount_percent: string;
    tax_percent: string;
    tax_rule_id?: number | null;
    tax_rule?: TaxRuleSummary | null;
    dpp_multiplier_snapshot?: string | null;
    dpp_amount?: string | null;
    tax_amount?: string | null;
    line_total: string;
    sales_order_item_id?: number | null;
    delivery_order_item_id?: number | null;
    notes?: string | null;
}

export interface CustomerInvoice extends BaseEntity, DocumentAttachment {
    ulid: string;
    invoice_number: string | null;
    customer: DocumentParty | null;
    branch: SimpleEntity | null;
    department: SimpleEntity | null;
    fiscal_year: SimpleEntity | null;
    invoice_date: string;
    due_date: string;
    payment_terms: string | null;
    currency: string;
    exchange_rate?: string | null;
    subtotal: string;
    tax_amount: string;
    discount_amount: string;
    grand_total: string;
    amount_received: string;
    credit_note_amount: string;
    down_payment_applied: string;
    amount_due: string;
    status: CustomerInvoiceStatus;
    notes?: string | null;
    journal_entry_id: number | null;
    created_by: SimpleEntity | null;
    sent_by: SimpleEntity | null;
    sent_at: string | null;
    items?: CustomerInvoiceItem[];
}

export interface CustomerInvoiceItemFormData {
    product_id?: string;
    product_label?: string;
    account_id: string;
    account_label?: string;
    unit_id?: string;
    unit_label?: string;
    description: string;
    quantity: number;
    unit_price: number;
    discount_percent?: number;
    tax_percent?: number;
    tax_rule_id?: string;
    tax_rule_label?: string;
    sales_order_item_id?: string;
    delivery_order_item_id?: string;
    notes?: string;
}

export interface CustomerInvoiceFormData {
    customer_id: string;
    branch_id: string;
    department_id?: string;
    fiscal_year_id: string;
    invoice_date: string;
    due_date: string;
    payment_terms?: string;
    currency: string;
    exchange_rate?: string | null;
    status: CustomerInvoiceStatus;
    notes?: string;
    items: CustomerInvoiceItemFormData[];
}

export interface CustomerInvoiceFilters {
    search: string;
    customer_id: string;
    branch_id: string;
    status: string;
    currency: string;
    invoice_date_from: string;
    invoice_date_to: string;
    due_date_from: string;
    due_date_to: string;
}
