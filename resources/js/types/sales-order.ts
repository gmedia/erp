import { BaseEntity, SimpleEntity } from './entity';
import {
    type SalesQuotationItemFormData,
    type SalesQuotationPriceSource,
} from './sales-quotation';

export type SalesOrderStatus =
    | 'draft'
    | 'pending_approval'
    | 'confirmed'
    | 'partially_delivered'
    | 'delivered'
    | 'partially_billed'
    | 'completed'
    | 'cancelled';

export type SalesOrderBillingMode = 'standard' | 'milestone';

export type SalesOrderItemType = 'stockable' | 'service' | 'non_stock';

export type SalesOrderMilestoneStatus = 'pending' | 'invoiced' | 'cancelled';

export interface SalesOrderItem {
    id: number;
    product_id: number | null;
    warehouse_id: number | null;
    item_type: SalesOrderItemType;
    unit_id: number | null;
    account_id: number | null;
    description: string;
    quantity: string;
    delivered_quantity: string;
    returned_quantity: string;
    billed_quantity: string;
    unit_price: string;
    price_source: SalesQuotationPriceSource;
    discount_percent: string;
    tax_group_id: number | null;
    tax_rule_id: number | null;
    tax_percent: string;
    is_tax_inclusive: boolean;
    tax_amount: string;
    line_total: string;
    sort_order: number;
    /** Belum tertutup stok, dalam satuan dokumen. Null bila tidak dihitung. */
    shortage_quantity?: string | null;
    /** Sama, dalam satuan stok produk. */
    shortage_stock_quantity?: string | null;
    product?: SimpleEntity | null;
    unit_label?: string | null;
    tax_group?: (SimpleEntity & { ulid?: string; code?: string }) | null;
}

export interface SalesOrderBillingMilestone {
    id: number;
    ulid: string;
    sequence: number;
    name: string;
    percentage: string;
    amount: string;
    due_condition: string | null;
    status: SalesOrderMilestoneStatus;
    customer_invoice_id: number | null;
}

/**
 * Pesanan penjualan. URL & aksi memakai `ulid` (Rule 10), bukan `id`.
 */
export interface SalesOrder extends BaseEntity {
    ulid: string;
    order_number: string;
    sales_quotation_id: number | null;
    customer:
        | (SimpleEntity & {
              category_id?: number | null;
              category?: SimpleEntity | null;
          })
        | null;
    branch: SimpleEntity | null;
    company: SimpleEntity | null;
    default_warehouse: SimpleEntity | null;
    department: SimpleEntity | null;
    creator: SimpleEntity | null;
    order_date: string;
    expected_delivery_date: string | null;
    billing_mode: SalesOrderBillingMode;
    currency: string;
    subtotal: string;
    discount_amount: string;
    tax_amount: string;
    grand_total: string;
    billed_amount: string;
    status: SalesOrderStatus;
    credit_override_approved: boolean;
    payment_terms: string | null;
    notes: string | null;
    confirmed_at: string | null;
    items?: SalesOrderItem[];
    billing_milestones?: SalesOrderBillingMilestone[] | null;
    stock_reservations_count?: number | null;
}

export interface SalesOrderMilestoneFormData {
    name: string;
    percentage: number;
    amount: number;
    due_condition?: string;
}

export type SalesOrderItemFormData = SalesQuotationItemFormData;

export interface SalesOrderFormData {
    customer_id: string;
    branch_id: string;
    department_id?: string;
    default_warehouse_id?: string;
    order_date: string;
    expected_delivery_date?: string;
    billing_mode: SalesOrderBillingMode;
    payment_terms?: string;
    notes?: string;
    items: SalesOrderItemFormData[];
    milestones: SalesOrderMilestoneFormData[];
}
