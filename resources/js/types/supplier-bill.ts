import { BaseEntity, SimpleEntity } from './entity';
import { type PurchaseTaxRuleSummary } from './tax';

export type SupplierBillStatus =
    | 'draft'
    | 'confirmed'
    | 'partially_paid'
    | 'paid'
    | 'overdue'
    | 'cancelled'
    | 'void';

export interface SupplierBillItem {
    id: number;
    product_id: number | null;
    product_name: string | null;
    account_id: number;
    account_name: string;
    description: string;
    quantity: string;
    unit_price: string;
    discount_percent: string;
    tax_percent: string;
    tax_rule_id?: number | null;
    tax_rule?: PurchaseTaxRuleSummary | null;
    dpp_multiplier_snapshot?: string | null;
    dpp_amount?: string | null;
    tax_amount?: string | null;
    line_total: string;
    purchase_order_item_id: number | null;
    goods_receipt_item_id: number | null;
    project_id: number | null;
    project_task_id: number | null;
    notes?: string | null;
}

export interface SupplierBill extends BaseEntity {
    ulid: string;
    bill_number: string | null;
    supplier: SimpleEntity | null;
    branch: SimpleEntity | null;
    department: SimpleEntity | null;
    fiscal_year: SimpleEntity | null;
    purchase_order: {
        id: number;
        ulid?: string | null;
        po_number: string | null;
    } | null;
    goods_receipt: { id: number; gr_number: string | null } | null;
    supplier_invoice_number: string | null;
    supplier_invoice_date: string | null;
    bill_date: string;
    due_date: string;
    payment_terms: string | null;
    currency: string;
    exchange_rate?: string | null;
    subtotal: string;
    tax_amount: string;
    discount_amount: string;
    grand_total: string;
    amount_paid: string;
    amount_due: string;
    status: SupplierBillStatus;
    notes?: string | null;
    journal_entry_id: number | null;
    created_by?: SimpleEntity | null;
    confirmed_by?: SimpleEntity | null;
    confirmed_at?: string | null;
    items?: SupplierBillItem[];
}

export interface SupplierBillItemFormData {
    product_id?: string;
    product_label?: string;
    account_id: string;
    account_label?: string;
    description: string;
    quantity: number;
    unit_price: number;
    discount_percent?: number;
    tax_percent?: number;
    tax_rule_id?: string;
    tax_rule_label?: string;
    purchase_order_item_id?: string;
    purchase_order_item_label?: string;
    goods_receipt_item_id?: string;
    project_id?: string;
    project_task_id?: string;
    notes?: string;
}

export interface SupplierBillFormData {
    bill_number?: string;
    supplier_id: string;
    branch_id: string;
    department_id?: string;
    fiscal_year_id: string;
    purchase_order_id?: string;
    goods_receipt_id?: string;
    supplier_invoice_number?: string;
    supplier_invoice_date?: string | null;
    bill_date: string;
    due_date: string;
    payment_terms?: string;
    currency: string;
    exchange_rate?: string | null;
    status: SupplierBillStatus;
    notes?: string;
    items: SupplierBillItemFormData[];
}

export interface SupplierBillFilters {
    search: string;
    supplier_id: string;
    branch_id: string;
    status: string;
    currency: string;
    bill_date_from: string;
    bill_date_to: string;
    due_date_from: string;
    due_date_to: string;
}
