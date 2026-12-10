/**
 * Tipe data portal eksternal pelanggan + back-office akun portal (T5B-PR3, #1294).
 *
 * Bentuk payload mengikuti `App\Http\Controllers\Portal\*` (T5B-PR1/PR2). Semua URL publik
 * memakai `ulid`; `id` numerik hanya untuk FK/payload dan tidak pernah dipakai di path (Rule 10).
 */

export interface PortalParty {
    id: number;
    ulid: string;
    name: string;
}

export interface PortalAccountCompany {
    id: number;
    name: string;
}

export interface PortalAccount {
    id: number;
    ulid: string;
    company_id: number;
    company?: PortalAccountCompany | null;
    portal_type: 'customer' | 'supplier';
    customer_id: number | null;
    supplier_id: number | null;
    customer?: PortalParty | null;
    supplier?: PortalParty | null;
    name: string;
    email: string;
    is_active: boolean;
    last_login_at: string | null;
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

export interface PortalSummary {
    customer: PortalParty;
    open_invoices_count: number;
    total_outstanding_amount: string;
    overdue_amount: string;
    active_sales_orders_count: number;
    recent_receipts_count: number;
    payment_gateway_available: boolean;
}

export interface PortalPaginationMeta {
    current_page: number;
    per_page: number;
    total: number;
    last_page: number;
    from?: number;
    to?: number;
}

export interface PortalPaginated<T> {
    data: T[];
    /** Optional: `$paginator->toArray()` menaruh kunci paginasi di level atas juga. */
    meta?: PortalPaginationMeta;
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
