/**
 * Tipe data portal eksternal (T5B-PR3 #1294 pelanggan, T5B-PR5 #1296 vendor).
 *
 * Bentuk objek mengikuti resource backend T5B-PR1/PR2/PR4. Semua URL publik memakai `ulid`;
 * `id` numerik hanya untuk FK payload dan tidak pernah dipakai di path (Rule 10).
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
    company?: PortalCompany | null;
    portal_type: PortalType;
    customer_id: number | null;
    supplier_id: number | null;
    customer?: PortalParty | null;
    supplier?: PortalParty | null;
    name: string;
    email: string;
    is_active: boolean;
    last_login_at?: string | null;
    last_login_ip?: string | null;
    created_at?: string | null;
    updated_at?: string | null;
}

export interface PortalLoginResponse {
    access_token: string;
    token_type: string;
    abilities: string[];
    account: PortalAccount;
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
    per_page: number;
    total: number;
    last_page: number;
    from?: number | null;
    to?: number | null;
}

export interface PortalPaginated<T> {
    data: T[];
    /** Optional: `$paginator->toArray()` menaruh kunci paginasi di level atas juga. */
    meta?: PortalPaginationMeta;
}

export interface PortalSummary {
    customer: PortalParty;
    open_invoices_count: number;
    total_outstanding_amount: string;
    overdue_amount: string;
    active_sales_orders_count: number;
    recent_receipts_count: number;
    payment_gateway_available: boolean;
}

export interface PortalInvoice {
    id: number;
    ulid: string;
    invoice_number: string;
    invoice_date: string;
    due_date: string;
    payment_terms?: string | null;
    currency: string;
    exchange_rate: string;
    subtotal: string;
    tax_amount: string;
    discount_amount: string;
    grand_total: string;
    amount_received: string;
    credit_note_amount: string;
    withholding_tax_amount: string;
    down_payment_applied: string;
    amount_due: string;
    outstanding_amount: string;
    status: string;
    is_overdue: boolean;
}

export interface PortalInvoiceItem {
    id: number;
    product_id: number | null;
    product_name: string | null;
    description: string | null;
    quantity: string;
    unit_name: string | null;
    unit_price: string;
    discount_percent: string;
    tax_percent: string;
    tax_amount: string;
    line_total: string;
    notes?: string | null;
}

export interface PortalTaxInvoice {
    id: number;
    ulid: string;
    document_kind: string;
    tax_invoice_number: string | null;
    transaction_code: string | null;
    tax_date: string;
    counterparty_name: string | null;
    currency: string;
    dpp_idr: string;
    ppn_idr: string;
    ppnbm_idr: string;
    status: string;
    approved_at: string | null;
}

export interface PortalPaymentIntent {
    id: number;
    ulid: string;
    merchant_reference: string;
    channel_category: string;
    channel_code: string;
    currency: string;
    requested_amount: string;
    customer_surcharge_amount: string;
    status: string;
    presentation_payload: {
        va_number?: string;
        qr_string?: string;
        [key: string]: unknown;
    } | null;
    expires_at: string;
    paid_at: string | null;
}

export interface PortalInvoiceDetail extends PortalInvoice {
    notes: string | null;
    items: PortalInvoiceItem[];
    tax_invoices: PortalTaxInvoice[];
    active_payment_intents: PortalPaymentIntent[];
}

export interface PortalDelivery {
    id: number;
    ulid: string;
    delivery_number: string;
    status: string;
    delivery_date: string;
    shipped_at: string | null;
    delivered_at: string | null;
    tracking_number: string | null;
    shipping_address: string | null;
}

export interface PortalOrder {
    id: number;
    ulid: string;
    order_number: string;
    order_date: string;
    expected_delivery_date: string | null;
    status: string;
    billing_mode: string;
    currency: string;
    exchange_rate: string;
    subtotal: string;
    discount_amount: string;
    tax_amount: string;
    grand_total: string;
    billed_amount: string;
    unbilled_amount: string;
    deliveries: PortalDelivery[];
}

export interface PortalOrderItem {
    id: number;
    product_id: number | null;
    product_name: string | null;
    description: string | null;
    quantity: string;
    delivered_quantity: string;
    billed_quantity: string;
    unit_name: string | null;
    unit_price: string;
    discount_percent: string;
    tax_percent: string;
    tax_amount: string;
    line_total: string;
}

export interface PortalOrderDetail extends PortalOrder {
    notes: string | null;
    items: PortalOrderItem[];
}

export interface PortalReceipt {
    id: number;
    ulid: string;
    receipt_number: string;
    receipt_date: string;
    payment_method: string;
    currency: string;
    exchange_rate: string;
    total_amount: string;
    total_allocated: string;
    total_unallocated: string;
    reference: string | null;
    status: string;
    confirmed_at: string | null;
}

export interface PortalReceiptAllocation {
    id: number;
    customer_invoice_id: number;
    customer_invoice_ulid: string;
    customer_invoice_number: string;
    allocated_amount: string;
    discount_given: string;
    withholding_amount: string;
    notes: string | null;
}

export interface PortalReceiptDetail extends PortalReceipt {
    notes: string | null;
    allocations: PortalReceiptAllocation[];
}

export interface PortalPaymentChannels {
    virtual_account: string[];
    qris: string[];
    sandbox: boolean;
    categories: string[];
}

export interface PortalAccountsMeta {
    company: {
        id: number;
        name: string;
        portal_enabled: boolean;
    } | null;
}

export interface PortalAccountFormData {
    portal_type: string;
    customer_id: string;
    supplier_id: string;
    name: string;
    email: string;
    password: string;
    is_active: boolean;
}

export interface PortalAccountPayload {
    portal_type?: string;
    customer_id?: number | null;
    supplier_id?: number | null;
    name: string;
    email: string;
    password?: string;
    is_active: boolean;
}

export interface PortalSupportTicketComment {
    ulid: string;
    author_type: 'staff' | 'customer';
    author_name: string | null;
    body: string;
    created_at: string | null;
}

export interface PortalSupportTicket {
    ulid: string;
    ticket_number: string;
    subject: string;
    description: string;
    category: string;
    priority: string;
    status: string;
    sla_state: string;
    first_response_due_at: string;
    resolution_due_at: string;
    first_responded_at: string | null;
    resolved_at: string | null;
    closed_at: string | null;
    customer_invoice: {
        ulid: string;
        invoice_number: string | null;
    } | null;
    sales_order: { ulid: string; order_number: string } | null;
    comments_count: number;
    created_at: string | null;
    updated_at: string | null;
}

export interface PortalSupportTicketDetail extends PortalSupportTicket {
    comments: PortalSupportTicketComment[];
}

export interface PortalSupportTicketCreatePayload {
    subject: string;
    description: string;
    category: string;
    priority: string;
}
