export type LandedCostStatus = 'draft' | 'posted' | 'cancelled';

export type LandedCostAllocationMethod = 'value' | 'quantity' | 'equal';

export type LandedCostType =
    | 'freight'
    | 'customs'
    | 'insurance'
    | 'handling'
    | 'other';

export interface LandedCostLine {
    id: number;
    cost_type: LandedCostType;
    description: string;
    supplier_id: number | null;
    supplier_bill_id: number | null;
    credit_account_id: number;
    amount: string;
    base_amount: string;
}

export interface LandedCostAllocation {
    id: number;
    goods_receipt_item_id: number;
    product_id: number;
    warehouse_id: number;
    original_qty: string;
    remaining_qty_at_post: string;
    allocated_amount: string;
    inventory_amount: string;
    cogs_amount: string;
    unit_cost_delta: string;
}

export interface LandedCost {
    id: number;
    ulid: string;
    landed_cost_number: string;
    company_id: number;
    branch_id: number;
    goods_receipt_id: number;
    cost_date: string;
    allocation_method: LandedCostAllocationMethod;
    currency: string;
    exchange_rate: string;
    total_cost: string;
    base_total_cost: string;
    status: LandedCostStatus;
    notes: string | null;
    posted_at: string | null;
    cancelled_at: string | null;
    lines?: LandedCostLine[];
    allocations?: LandedCostAllocation[];
    branch?: { id: number; name: string } | null;
    goods_receipt?: {
        id: number;
        gr_number: string;
        status: string;
    } | null;
    created_at: string;
    updated_at: string;
}

export interface LandedCostLineFormValue {
    cost_type: string;
    description: string;
    supplier_id: string;
    supplier_label: string;
    supplier_bill_id: string;
    supplier_bill_label: string;
    credit_account_id: string;
    credit_account_label: string;
    amount: string;
}

export interface LandedCostFormValues {
    branch_id: string;
    goods_receipt_id: string;
    cost_date: string;
    allocation_method: string;
    currency: string;
    exchange_rate: string;
    notes: string;
    lines: LandedCostLineFormValue[];
}

export interface LandedCostPayload {
    branch_id: number;
    goods_receipt_id: number;
    cost_date: string;
    allocation_method: LandedCostAllocationMethod;
    currency: string;
    exchange_rate: string | null;
    notes: string | null;
    lines: Array<{
        cost_type: LandedCostType;
        description: string;
        supplier_id: number | null;
        supplier_bill_id: number | null;
        credit_account_id: number;
        amount: string;
    }>;
}
