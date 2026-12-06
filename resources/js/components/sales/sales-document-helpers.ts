import {
    prefillArray,
    prefillId,
    prefillNumber,
    prefillString,
} from '@/lib/assistant-draft-prefill';
import { type SalesQuotationItemFormData } from '@/types/sales-quotation';

type CustomerCategoryCarrier = {
    category?: { id?: number | null } | null;
    category_id?: number | null;
};

export type SalesDocumentCustomerCarrier = {
    customer?: CustomerCategoryCarrier | null;
};

export const customerCategoryIdOf = (
    document?: SalesDocumentCustomerCarrier | null,
): string => {
    const id =
        document?.customer?.category?.id ?? document?.customer?.category_id;

    return id ? String(id) : '';
};

export type SalesDocumentItemSource = {
    item_type: SalesQuotationItemFormData['item_type'];
    product_id: number | null;
    product?: { name?: string | null } | null;
    unit_id: number | null;
    unit?: { name?: string | null } | null;
    account_id?: number | null;
    account?: { name?: string | null } | null;
    warehouse_id?: number | null;
    warehouse?: { name?: string | null } | null;
    description: string | null;
    quantity: string;
    unit_price: string;
    price_source: SalesQuotationItemFormData['price_source'];
    is_tax_inclusive: boolean;
    discount_percent: string;
    tax_group_id: number | null;
    tax_group?: { name?: string | null } | null;
    tax_percent: string;
};

export const mapSalesItemsToFormDefaults = (
    items: SalesDocumentItemSource[] | null | undefined,
): SalesQuotationItemFormData[] =>
    (items ?? []).map((it) => ({
        item_type: it.item_type,
        product_id: it.product_id ? String(it.product_id) : '',
        product_label: it.product?.name ?? '',
        unit_id: it.unit_id ? String(it.unit_id) : '',
        unit_label: it.unit?.name ?? '',
        account_id: it.account_id ? String(it.account_id) : '',
        account_label: it.account?.name ?? '',
        warehouse_id: it.warehouse_id ? String(it.warehouse_id) : '',
        warehouse_label: it.warehouse?.name ?? '',
        description: it.description || '',
        quantity: Number(it.quantity || 0),
        unit_price: Number(it.unit_price || 0),
        price_source: it.price_source,
        is_tax_inclusive: Boolean(it.is_tax_inclusive),
        discount_percent: Number(it.discount_percent || 0),
        tax_group_id: it.tax_group_id ? String(it.tax_group_id) : '',
        tax_group_label: it.tax_group?.name ?? '',
        tax_percent: Number(it.tax_percent || 0),
    }));

export const mapSalesDraftItemsToFormDefaults = (
    value: unknown,
): SalesQuotationItemFormData[] =>
    prefillArray(value).map((row) => ({
        item_type: 'stockable',
        product_id: prefillId(row.product_id),
        product_label: '',
        unit_id: prefillId(row.unit_id),
        unit_label: '',
        account_id: '',
        account_label: '',
        warehouse_id: '',
        warehouse_label: '',
        description: prefillString(row.description) ?? '',
        quantity: prefillNumber(row.quantity),
        unit_price: prefillNumber(row.unit_price),
        price_source: 'manual_override',
        is_tax_inclusive: false,
        discount_percent: 0,
        tax_group_id: '',
        tax_group_label: '',
        tax_percent: 0,
    }));
