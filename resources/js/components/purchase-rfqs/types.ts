export const PURCHASE_RFQ_STATUSES = [
    'draft',
    'sent',
    'evaluating',
    'awarded',
    'cancelled',
] as const;

export type PurchaseRfqStatus = (typeof PURCHASE_RFQ_STATUSES)[number];

export const PURCHASE_RFQ_SUPPLIER_STATUSES = [
    'invited',
    'quoted',
    'declined',
] as const;

export type PurchaseRfqSupplierStatus =
    (typeof PURCHASE_RFQ_SUPPLIER_STATUSES)[number];

export interface PurchaseRfqItem {
    id: number;
    purchase_rfq_id?: number;
    product_id: number | null;
    unit_id: number | null;
    description: string;
    quantity: string;
    target_unit_price: string | null;
    notes: string | null;
    product?: {
        id: number;
        ulid: string;
        code: string;
        name: string;
    } | null;
    unit?: { id: number; name: string; symbol: string } | null;
}

export interface PurchaseRfqQuote {
    id: number;
    purchase_rfq_id?: number;
    purchase_rfq_supplier_id: number;
    purchase_rfq_item_id: number;
    unit_price: string;
    lead_time_days: number | null;
    validity_date: string | null;
    notes: string | null;
    is_selected: boolean;
}

export interface PurchaseRfqSupplier {
    id: number;
    purchase_rfq_id?: number;
    supplier_id: number;
    supplier?: {
        id: number;
        ulid: string;
        name: string;
        email: string | null;
    } | null;
    invited_at: string | null;
    responded_at: string | null;
    status: PurchaseRfqSupplierStatus | string;
    notes: string | null;
    quotes?: PurchaseRfqQuote[];
}

export interface PurchaseRfq {
    id: number;
    ulid: string;
    company_id: number;
    branch_id: number | null;
    branch?: { id: number; ulid: string | null; name: string | null } | null;
    purchase_request_id: number | null;
    purchase_request?: {
        id: number;
        ulid: string | null;
        pr_number: string | null;
        status: string | null;
    } | null;
    number: string;
    title: string;
    currency_code: string;
    due_date: string;
    status: PurchaseRfqStatus | string;
    awarded_supplier_id: number | null;
    awarded_supplier?: {
        id: number;
        ulid: string | null;
        name: string | null;
    } | null;
    awarded_purchase_order_id: number | null;
    awarded_purchase_order?: {
        id: number;
        ulid: string | null;
        po_number: string | null;
        status: string | null;
    } | null;
    notes: string | null;
    sent_at: string | null;
    awarded_at: string | null;
    cancelled_at: string | null;
    cancellation_reason: string | null;
    items_count?: number | null;
    suppliers_count?: number | null;
    quotes_count?: number | null;
    items?: PurchaseRfqItem[];
    suppliers?: PurchaseRfqSupplier[];
    quotes?: PurchaseRfqQuote[];
    created_at: string | null;
    updated_at: string | null;
}

export interface PurchaseRfqComparisonQuote {
    id: number;
    purchase_rfq_quote_id: number;
    purchase_rfq_supplier_id: number;
    purchase_rfq_item_id: number;
    item_id: number;
    supplier_id: number;
    unit_price: string;
    lead_time_days: number | null;
    validity_date: string | null;
    notes: string | null;
    is_selected: boolean;
    line_total: string;
    is_lowest_unit_price: boolean;
    is_fastest_lead_time: boolean;
}

export interface PurchaseRfqComparisonItem {
    id: number;
    purchase_rfq_item_id: number;
    product_id: number | null;
    unit_id: number | null;
    description: string;
    quantity: string;
    target_unit_price: string | null;
    lowest_unit_price: string | null;
    fastest_lead_time_days: number | null;
    quotes: PurchaseRfqComparisonQuote[];
}

export interface PurchaseRfqComparisonSupplier {
    purchase_rfq_supplier_id: number;
    supplier_id: number;
    supplier_name: string | null;
    status: string;
    complete: boolean;
    is_complete: boolean;
    quoted_items_count: number;
    total_items_count: number;
    total_amount: string;
    total: string;
    total_lead_time_days: number | null;
    max_lead_time_days: number | null;
    is_recommended: boolean;
    quotes: PurchaseRfqComparisonQuote[];
}

export interface PurchaseRfqComparison {
    purchase_rfq_id: number;
    purchase_rfq_ulid: string;
    status: string;
    currency_code: string;
    items: PurchaseRfqComparisonItem[];
    suppliers: PurchaseRfqComparisonSupplier[];
    recommended_supplier_id: number | null;
    recommended_purchase_rfq_supplier_id: number | null;
    recommended_total_amount: string | null;
    matrix?: {
        items: PurchaseRfqComparisonItem[];
        suppliers: PurchaseRfqComparisonSupplier[];
        recommended_supplier_id: number | null;
        recommended_purchase_rfq_supplier_id: number | null;
        recommended_total_amount: string | null;
    };
}

export interface PurchaseRfqItemPayload {
    product_id: number | null;
    unit_id: number | null;
    description: string | null;
    quantity: number;
    target_unit_price: number | null;
    notes: string | null;
}

export interface PurchaseRfqSupplierPayload {
    supplier_id: number;
    notes: string | null;
}

export interface PurchaseRfqPayload {
    title: string;
    number?: string | null;
    branch_id?: number | null;
    purchase_request_id?: number | null;
    currency_code?: string;
    due_date: string;
    notes?: string | null;
    items?: PurchaseRfqItemPayload[];
    suppliers?: PurchaseRfqSupplierPayload[];
}

export interface PurchaseRfqQuotePayload {
    supplier_id: number;
    purchase_rfq_item_id: number;
    unit_price: number;
    lead_time_days: number | null;
    validity_date: string | null;
    notes: string | null;
}

export interface PurchaseRfqAwardPayload {
    supplier_id: number;
    warehouse_id: number;
    order_date?: string | null;
    expected_delivery_date?: string | null;
    payment_terms?: string | null;
    notes?: string | null;
    shipping_address?: string | null;
}
