export type ProductionOrderStatus =
    | 'draft'
    | 'released'
    | 'in_progress'
    | 'completed'
    | 'cancelled';

export interface ProductionOrderNamedRef {
    id: number;
    name: string;
}

export interface ProductionOrderProductRef extends ProductionOrderNamedRef {
    code: string;
    tracking_mode?: 'none' | 'lot' | 'serial' | null;
}

export interface ProductionOrderWarehouseRef extends ProductionOrderNamedRef {
    code: string;
}

export interface ProductionOrderUnitRef extends ProductionOrderNamedRef {
    symbol?: string | null;
}

export interface ProductionOrderJournalRef {
    id: number;
    entry_number: string;
}

export interface ProductionOrderLineItem {
    id: number;
    product_id: number;
    product: ProductionOrderProductRef;
    quantity_planned: string;
    quantity_used: string;
    unit_id: number | null;
    unit: ProductionOrderUnitRef | null;
    waste_percentage: string;
    warehouse_id: number | null;
    warehouse: ProductionOrderWarehouseRef | null;
    product_lot_id: number | null;
    product_lot: { id: number; ulid: string; lot_number: string } | null;
    notes: string | null;
}

export interface ProductionOrderBomVersionRef {
    id: number;
    ulid: string;
    version_number: number;
    status: string;
    bom: { ulid: string; code: string; name: string };
}

export interface ProductionOrderItem {
    id: number;
    ulid: string;
    order_number: string;
    status: ProductionOrderStatus;
    product_id: number;
    product: ProductionOrderProductRef;
    quantity: string;
    unit_id: number | null;
    unit: ProductionOrderUnitRef | null;
    branch_id: number | null;
    branch: ProductionOrderNamedRef | null;
    bom_version_id: number | null;
    bom_version: ProductionOrderBomVersionRef | null;
    source_warehouse_id: number | null;
    source_warehouse: ProductionOrderWarehouseRef | null;
    target_warehouse_id: number | null;
    target_warehouse: ProductionOrderWarehouseRef | null;
    sales_order_id: number | null;
    sales_order: { id: number; order_number: string } | null;
    planned_start_date: string | null;
    planned_end_date: string | null;
    actual_start_date: string | null;
    actual_end_date: string | null;
    quantity_completed: string;
    quantity_scrapped: string;
    material_cost: string;
    overhead_cost: string;
    variance_cost: string;
    total_cost: string;
    wip_journal: ProductionOrderJournalRef | null;
    completion_journal: ProductionOrderJournalRef | null;
    notes: string | null;
    submitted_at: string | null;
    released_at: string | null;
    creator: ProductionOrderNamedRef | null;
    items: ProductionOrderLineItem[];
}

export interface ProductionOrderSummary {
    total: number;
    draft: number;
    released: number;
    in_progress: number;
    completed: number;
    cancelled: number;
}

/** Produk pada hasil `/api/products` untuk pemilih produk jadi. */
export interface ProductionOrderProductOption {
    id: number;
    code: string;
    name: string;
    type: string;
    unit?: { id: number | null; name: string | null } | null;
}

export interface ProductionOrderBomOption {
    ulid: string;
    code: string;
    name: string;
    versions: Array<{
        id: number;
        ulid: string;
        version_number: number;
        status: string;
        lines: Array<{
            id: number;
            raw_material: { code: string; name: string };
            quantity: string;
            waste_percentage: string;
            unit: { name: string } | null;
        }>;
    }>;
}

export interface ProductLotOption {
    id: number;
    ulid: string;
    lot_number: string;
    available_quantity: string;
}
