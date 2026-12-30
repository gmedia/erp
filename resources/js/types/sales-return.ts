import { BaseEntity, SimpleEntity } from './entity';

export type SalesReturnStatus = 'draft' | 'confirmed' | 'cancelled';

export interface SalesReturnItem {
    id: number;
    delivery_order_item_id: number;
    sales_order_item_id: number | null;
    product: SimpleEntity | null;
    unit: SimpleEntity | null;
    tax_group_id: number | null;
    quantity: string;
    unit_price: string;
    unit_cost: string;
    cogs_amount: string;
    subtotal: string;
    tax_amount: string;
    line_total: string;
    notes: string | null;
}

/**
 * Retur penjualan. URL & aksi memakai `ulid` (Rule 10), bukan `id`.
 */
export interface SalesReturn extends BaseEntity {
    ulid: string;
    return_number: string | null;
    status: SalesReturnStatus;
    return_date: string;
    reason: string;
    notes: string | null;
    customer: SimpleEntity | null;
    branch: SimpleEntity | null;
    warehouse: (SimpleEntity & { branch_id?: number }) | null;
    sales_order: { id: number; ulid: string; order_number: string } | null;
    delivery_order: {
        id: number;
        ulid: string;
        delivery_number: string;
    } | null;
    customer_invoice: {
        id: number;
        ulid: string;
        invoice_number: string;
    } | null;
    credit_note: {
        id: number;
        ulid: string;
        credit_note_number: string;
        status: string;
    } | null;
    tax_invoice: {
        id: number;
        ulid: string;
        tax_invoice_number: string;
        document_kind: string;
        status: string;
    } | null;
    subtotal: string;
    tax_amount: string;
    grand_total: string;
    confirmed_at: string | null;
    cancelled_at: string | null;
    items: SalesReturnItem[];
}

/** Surat jalan yang bisa diretur (dispatched/delivered), dari `delivery-order-options`. */
export interface SalesReturnDeliveryOrderOption {
    id: number;
    ulid: string;
    name: string;
    delivery_number: string;
    customer: SimpleEntity | null;
    branch_id: number;
    warehouse_id: number | null;
    status: string;
}

/** Baris surat jalan + sisa yang masih bisa diretur, dari `.../{ulid}/items`. */
export interface SalesReturnDeliveryOrderItemOption {
    id: number;
    sales_order_item_id: number | null;
    product: SimpleEntity | null;
    unit: SimpleEntity | null;
    quantity_delivered: string;
    returnable_quantity: string;
    unit_cost: string;
    unit_price: string;
}

export interface SalesReturnFormItem {
    delivery_order_item_id: string;
    product_label: string;
    unit_label?: string;
    returnable_quantity: string;
    quantity: number;
    unit_price: number;
    notes: string;
}

export interface SalesReturnFormData {
    delivery_order_id: string;
    delivery_order_label: string;
    return_date: string;
    reason: string;
    notes: string;
    items: SalesReturnFormItem[];
}
