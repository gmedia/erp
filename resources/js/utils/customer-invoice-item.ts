import {
    type CustomerInvoiceItem,
    type CustomerInvoiceItemFormData,
} from '@/types/customer-invoice';

export const customerInvoiceItemToFormData = (
    item: CustomerInvoiceItem,
): CustomerInvoiceItemFormData => ({
    product_id: item.product_id ? String(item.product_id) : '',
    product_label: item.product_name || '',
    account_id: item.account_id ? String(item.account_id) : '',
    account_label: item.account_name || '',
    unit_id: item.unit_id ? String(item.unit_id) : '',
    unit_label: item.unit_name || '',
    description: item.description || '',
    quantity: Number(item.quantity || 0),
    unit_price: Number(item.unit_price || 0),
    discount_percent: Number(item.discount_percent || 0),
    tax_percent: Number(item.tax_percent || 0),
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
    sales_order_item_id: item?.sales_order_item_id || '',
    delivery_order_item_id: item?.delivery_order_item_id || '',
    notes: item?.notes || '',
});
