export type MrpRunStatus = 'completed' | 'recommendations_generated';

export type MrpRecommendedAction =
    | 'none'
    | 'purchase_request'
    | 'production_order';

export interface MrpNamedRef {
    id: number;
    name: string;
}

export interface MrpCodedRef extends MrpNamedRef {
    code: string;
}

export interface MrpGeneratedPurchaseRequest {
    id: number;
    pr_number: string;
    status: string;
}

export interface MrpGeneratedProductionOrder {
    id: number;
    ulid: string;
    order_number: string;
    status: string;
}

/** Kuantitas decimal(15,4) dibaca sebagai string agar tidak kehilangan presisi. */
export interface MrpRunLineItem {
    id: number;
    product_id: number;
    product: MrpCodedRef;
    warehouse_id: number;
    warehouse: MrpCodedRef;
    so_gross_demand_qty: string;
    mo_gross_demand_qty: string;
    gross_demand_qty: string;
    on_hand_qty: string;
    reserved_qty: string;
    inbound_po_qty: string;
    inbound_mo_qty: string;
    min_qty: string;
    net_available_qty: string;
    net_shortage_qty: string;
    recommended_action: MrpRecommendedAction;
    generated_purchase_request: MrpGeneratedPurchaseRequest | null;
    generated_production_order: MrpGeneratedProductionOrder | null;
}

export interface MrpRunItem {
    id: number;
    ulid: string;
    run_number: string;
    status: MrpRunStatus;
    branch_id: number | null;
    branch: MrpNamedRef | null;
    warehouse_id: number | null;
    warehouse: MrpCodedRef | null;
    horizon_date: string;
    total_items_analyzed: number;
    shortage_items_count: number;
    generated_pr_count: number;
    generated_mo_count: number;
    notes: string | null;
    creator: MrpNamedRef | null;
    created_at: string | null;
    lines: MrpRunLineItem[] | null;
}
