/**
 * Tipe payload portal vendor (T5B-PR5, #1296).
 *
 * Bentuk objek mengikuti resource backend T5B-PR4:
 * `VendorPortalPurchaseOrderResource`, `VendorPortalBillResource`,
 * `VendorPortalPaymentResource`, dan `PortalAccountResource`.
 * `ulid` dipakai untuk URL API; `id` numerik hanya untuk FK payload.
 */

export interface PortalCompany {
    id: number;
    name: string;
}

export interface PortalParty {
    id: number;
    ulid: string;
    name: string;
}

export type PortalType = 'customer' | 'supplier';

export interface PortalAccount {
    id: number;
    ulid: string;
    company_id: number;
    company?: PortalCompany;
    portal_type: PortalType;
    customer_id: number | null;
    supplier_id: number | null;
    customer?: PortalParty | null;
    supplier?: PortalParty | null;
    name: string;
    email: string;
    is_active: boolean;
    last_login_at?: string | null;
}

export interface PortalVendorSummary {
    open_purchase_orders_count: number;
    submitted_bills_count: number;
    pending_payment_amount: string;
    paid_amount_ytd: string;
}

export interface PortalPurchaseOrderItem {
    id: number;
    product_id: number | null;
    product_name: string | null;
    unit: string | null;
    quantity: string;
    quantity_received: string;
    unit_price: string;
    discount_percent: string;
    tax_percent: string;
    line_total: string;
    notes: string | null;
}

export interface PortalPurchaseOrder {
    id: number;
    ulid: string;
    po_number: string;
    order_date: string;
    expected_delivery_date: string | null;
    payment_terms: string | null;
    currency: string;
    subtotal: string;
    tax_amount: string;
    discount_amount: string;
    grand_total: string;
    status: string;
    notes: string | null;
    items_count?: number;
    supplier_acknowledged_at: string | null;
    items: PortalPurchaseOrderItem[];
}

export interface PortalBillItem {
    id: number;
    purchase_order_item_id: number | null;
    product_id: number | null;
    product_name: string | null;
    description: string | null;
    quantity: string;
    unit_price: string;
    discount_percent: string;
    tax_percent: string;
    line_total: string;
    notes: string | null;
}

export interface PortalBillPurchaseOrder {
    id: number;
    ulid: string | null;
    po_number: string | null;
}

export interface PortalBill {
    id: number;
    ulid: string;
    bill_number: string;
    purchase_order: PortalBillPurchaseOrder | null;
    supplier_invoice_number: string;
    supplier_invoice_date: string | null;
    bill_date: string;
    due_date: string;
    payment_terms: string | null;
    currency: string;
    subtotal: string;
    tax_amount: string;
    discount_amount: string;
    grand_total: string;
    amount_paid: string;
    amount_due: string;
    status: string;
    notes: string | null;
    submitted_via_portal: boolean;
    attachment_original_name: string | null;
    items: PortalBillItem[];
}

export interface PortalPaymentAllocation {
    bill_ulid: string;
    bill_number: string;
    allocated_amount: string;
}

export interface PortalPayment {
    id: number;
    ulid: string;
    payment_number: string;
    payment_date: string;
    payment_method: string;
    currency: string;
    total_amount: string;
    total_allocated: string;
    total_unallocated: string;
    reference: string | null;
    status: string;
    notes: string | null;
    allocations: PortalPaymentAllocation[];
}

export interface PortalPaginationMeta {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
}

export interface PortalPaginated<T> {
    data: T[];
    meta?: PortalPaginationMeta;
}

export interface PortalLoginResponse {
    access_token: string;
    token_type: string;
    abilities: string[];
    account: PortalAccount;
}
