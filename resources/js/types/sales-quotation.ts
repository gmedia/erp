import { BaseEntity, DocumentParty, SimpleEntity } from './entity';

export type SalesQuotationStatus =
    | 'draft'
    | 'pending_approval'
    | 'approved'
    | 'sent'
    | 'accepted'
    | 'rejected'
    | 'expired'
    | 'converted'
    | 'cancelled';

export type SalesQuotationItemType = 'stockable' | 'service' | 'non_stock';

export type SalesQuotationPriceSource =
    'price_list' | 'catalog_default' | 'manual_override';

export interface SalesQuotationItem {
    id: number;
    product_id: number | null;
    item_type: SalesQuotationItemType;
    unit_id: number | null;
    account_id: number | null;
    description: string;
    quantity: string;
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
    product?: SimpleEntity | null;
    unit?: SimpleEntity | null;
    account?: SimpleEntity | null;
    tax_group?: (SimpleEntity & { ulid?: string; code?: string }) | null;
}

/**
 * Penawaran penjualan. URL & aksi memakai `ulid` (Rule 10), bukan `id`.
 */
export interface SalesQuotation extends BaseEntity {
    ulid: string;
    quotation_number: string;
    customer:
        | (DocumentParty & {
              category_id?: number | null;
              category?: SimpleEntity | null;
          })
        | null;
    branch: SimpleEntity | null;
    company: SimpleEntity | null;
    department: SimpleEntity | null;
    creator: SimpleEntity | null;
    quotation_date: string;
    valid_until: string | null;
    currency: string;
    subtotal: string;
    discount_amount: string;
    tax_amount: string;
    grand_total: string;
    status: SalesQuotationStatus;
    payment_terms: string | null;
    notes: string | null;
    items?: SalesQuotationItem[];
}

export interface SalesQuotationItemFormData {
    item_type: SalesQuotationItemType;
    product_id: string;
    product_label: string;
    unit_id: string;
    unit_label: string;
    account_id?: string;
    account_label?: string;
    warehouse_id?: string;
    warehouse_label?: string;
    description: string;
    quantity: number;
    unit_price: number;
    price_source: SalesQuotationPriceSource;
    is_tax_inclusive?: boolean;
    discount_percent: number;
    tax_group_id: string;
    tax_group_label: string;
    tax_percent?: number;
}

export interface SalesQuotationFormData {
    customer_id: string;
    branch_id: string;
    department_id?: string;
    quotation_date: string;
    valid_until?: string;
    payment_terms?: string;
    notes?: string;
    items: SalesQuotationItemFormData[];
}
