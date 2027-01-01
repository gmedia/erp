import {
    type SupplierBillItem,
    type SupplierBillItemFormData,
} from '@/types/supplier-bill';

export const supplierBillItemToFormData = (
    item: SupplierBillItem,
): SupplierBillItemFormData => ({
    product_id: item.product_id ? String(item.product_id) : '',
    product_label: item.product_name || '',
    account_id: item.account_id ? String(item.account_id) : '',
    account_label: item.account_name || '',
    description: item.description || '',
    quantity: Number(item.quantity || 0),
    unit_price: Number(item.unit_price || 0),
    discount_percent: Number(item.discount_percent || 0),
    tax_percent: Number(item.tax_percent || 0),
    tax_rule_id: item.tax_rule_id ? String(item.tax_rule_id) : '',
    tax_rule_label: item.tax_rule
        ? `${item.tax_rule.code} - ${item.tax_rule.name}`
        : '',
    purchase_order_item_id: item.purchase_order_item_id
        ? String(item.purchase_order_item_id)
        : '',
    purchase_order_item_label: item.purchase_order_item_id
        ? item.product_name || item.description || ''
        : '',
    goods_receipt_item_id: item.goods_receipt_item_id
        ? String(item.goods_receipt_item_id)
        : '',
    project_id: item.project_id ? String(item.project_id) : '',
    project_task_id: item.project_task_id ? String(item.project_task_id) : '',
    notes: item.notes || '',
});

/**
 * Nilai awal dialog baris. Tag proyek tidak tampil di dialog, tetapi harus ikut tersimpan: baris hasil
 * dialog menggantikan seluruh baris di form (#2016).
 */
export const getSupplierBillItemDefaults = (
    item: SupplierBillItemFormData | null,
): SupplierBillItemFormData => ({
    product_id: item?.product_id || '',
    product_label: item?.product_label || '',
    account_id: item?.account_id || '',
    account_label: item?.account_label || '',
    description: item?.description || '',
    quantity: item ? Number(item.quantity || 0) : 1,
    unit_price: Number(item?.unit_price || 0),
    discount_percent: Number(item?.discount_percent || 0),
    tax_percent: Number(item?.tax_percent || 0),
    tax_rule_id: item?.tax_rule_id || '',
    tax_rule_label: item?.tax_rule_label || '',
    purchase_order_item_id: item?.purchase_order_item_id || '',
    purchase_order_item_label: item?.purchase_order_item_label || '',
    goods_receipt_item_id: item?.goods_receipt_item_id || '',
    project_id: item?.project_id || '',
    project_task_id: item?.project_task_id || '',
    notes: item?.notes || '',
});
