export const formatItemReference = (label?: string, id?: string) => {
    if (label) {
        return label;
    }

    if (id) {
        return `#${id}`;
    }

    return '-';
};

export const purchaseOrderOptionLabel = (purchaseOrder: {
    id: number;
    po_number?: string | null;
}) =>
    formatItemReference(
        purchaseOrder.po_number ?? undefined,
        String(purchaseOrder.id),
    );

export const goodsReceiptOptionLabel = (goodsReceipt: {
    id: number;
    gr_number?: string | null;
}) =>
    formatItemReference(
        goodsReceipt.gr_number ?? undefined,
        String(goodsReceipt.id),
    );

export const inventoryStocktakeOptionLabel = (inventoryStocktake: {
    id: number;
    stocktake_number?: string | null;
}) =>
    formatItemReference(
        inventoryStocktake.stocktake_number ?? undefined,
        String(inventoryStocktake.id),
    );

export const omitItemDisplayLabels = <
    T extends {
        product_label?: string;
        unit_label?: string;
        purchase_order_item_label?: string;
        goods_receipt_item_label?: string;
        tax_rule_label?: string;
    },
>(
    item: T,
) => {
    const nextItem = { ...item };
    delete nextItem.product_label;
    delete nextItem.unit_label;
    delete nextItem.purchase_order_item_label;
    delete nextItem.goods_receipt_item_label;
    delete nextItem.tax_rule_label;

    return nextItem;
};
