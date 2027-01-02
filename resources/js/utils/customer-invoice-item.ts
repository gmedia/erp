import {
    type CustomerInvoiceItem,
    type CustomerInvoiceItemFormData,
} from '@/types/customer-invoice';

export const customerInvoiceItemToFormData = (
    item: CustomerInvoiceItem,
): CustomerInvoiceItemFormData => ({
    product_id: item.product?.id ? String(item.product.id) : '',
    product_label: item.product?.name || '',
    account_id: item.account_id ? String(item.account_id) : '',
    account_label: item.account_name || '',
    unit_id: item.unit?.id ? String(item.unit.id) : '',
    unit_label: item.unit?.name || '',
    description: item.description || '',
    quantity: Number(item.quantity || 0),
    unit_price: Number(item.unit_price || 0),
    discount_percent: Number(item.discount_percent || 0),
    tax_percent: Number(item.tax_percent || 0),
    tax_rule_id: item.tax_rule_id ? String(item.tax_rule_id) : '',
    tax_rule_label: item.tax_rule
        ? `${item.tax_rule.code} - ${item.tax_rule.name}`
        : '',
    sales_order_item_id: item.sales_order_item_id
        ? String(item.sales_order_item_id)
        : '',
    delivery_order_item_id: item.delivery_order_item_id
        ? String(item.delivery_order_item_id)
        : '',
    notes: item.notes || '',
});

/**
 * Nilai awal dialog baris. Tautan pesanan dan surat jalan tidak tampil di dialog, tetapi harus ikut
 * tersimpan: baris hasil dialog menggantikan seluruh baris di form (#2006).
 */
export const getCustomerInvoiceItemDefaults = (
    item: CustomerInvoiceItemFormData | null,
): CustomerInvoiceItemFormData => ({
    product_id: item?.product_id || '',
    product_label: item?.product_label || '',
    account_id: item?.account_id || '',
    account_label: item?.account_label || '',
    unit_id: item?.unit_id || '',
    unit_label: item?.unit_label || '',
    description: item?.description || '',
    quantity: item ? Number(item.quantity || 0) : 1,
    unit_price: Number(item?.unit_price || 0),
    discount_percent: Number(item?.discount_percent || 0),
    tax_percent: Number(item?.tax_percent || 0),
    tax_rule_id: item?.tax_rule_id || '',
    tax_rule_label: item?.tax_rule_label || '',
    sales_order_item_id: item?.sales_order_item_id || '',
    delivery_order_item_id: item?.delivery_order_item_id || '',
    notes: item?.notes || '',
});
