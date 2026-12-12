export type PaginatedResponse<T> = {
    data: T[];
    meta?: {
        current_page: number;
        per_page: number;
        total: number;
        last_page: number;
        from: number | null;
        to: number | null;
    };
};

export type WarehouseOption = {
    id: number;
    ulid: string;
    code: string | null;
    name: string;
    branch_id: number | null;
};

export type WmsZone = {
    id: number;
    ulid: string;
    company_id: number;
    warehouse_id: number;
    code: string;
    name: string;
    zone_type: string;
    temperature_class: string;
    is_active: boolean;
    warehouse?: WarehouseOption;
};

export type WmsRack = {
    id: number;
    ulid: string;
    company_id: number;
    warehouse_id: number;
    warehouse_zone_id: number;
    code: string;
    name: string;
    aisle: string | null;
    max_weight_kg: string | null;
    is_active: boolean;
    zone?: Pick<WmsZone, 'id' | 'ulid' | 'code' | 'name'>;
    warehouse?: WarehouseOption;
};

export type WmsBin = {
    id: number;
    ulid: string;
    company_id: number;
    warehouse_id: number;
    warehouse_zone_id: number;
    warehouse_rack_id: number | null;
    code: string;
    barcode: string | null;
    level: string | null;
    position: string | null;
    bin_type: string;
    max_weight_kg: string | null;
    max_volume_m3: string | null;
    max_units: string | null;
    pick_sequence: number;
    is_pickable: boolean;
    is_putaway_allowed: boolean;
    is_active: boolean;
    zone?: Pick<WmsZone, 'id' | 'ulid' | 'code' | 'name'>;
    rack?: Pick<WmsRack, 'id' | 'ulid' | 'code' | 'name'> | null;
    warehouse?: WarehouseOption;
};

export type PickTaskAllocation = {
    id: number;
    ulid: string;
    delivery_order_id: number | null;
    delivery_order_item_id: number | null;
    target_staging_bin_id: number | null;
    allocated_qty: string;
    sorted_qty: string;
    status: string;
    delivery_order?: {
        id: number;
        ulid: string;
        delivery_number: string;
    } | null;
    target_staging_bin?: {
        id: number;
        ulid: string;
        code: string;
        barcode: string | null;
    } | null;
};

export type PickWaveTask = {
    id: number;
    ulid: string;
    pick_sequence: number;
    requested_qty: string;
    picked_qty: string;
    status: string;
    delivery_order_id: number | null;
    delivery_order_item_id: number | null;
    product_lot_id: number | null;
    product?: { id: number; code: string; name: string };
    lot?: { id: number; lot_number: string; expiry_date: string | null } | null;
    source_bin?: {
        id: number;
        ulid: string;
        code: string;
        barcode: string | null;
    };
    target_staging_bin?: {
        id: number;
        ulid: string;
        code: string;
    } | null;
    allocations?: PickTaskAllocation[];
};

export type PickWave = {
    id: number;
    ulid: string;
    wave_number: string;
    status: string;
    picking_mode: string;
    warehouse_id: number;
    staging_bin_id: number | null;
    released_at: string | null;
    completed_at: string | null;
    created_at: string;
    warehouse?: WarehouseOption;
    staging_bin?: {
        id: number;
        ulid: string;
        code: string;
        barcode: string | null;
    } | null;
    tasks?: PickWaveTask[];
    tasks_count?: number;
};

export type PickListDocument = {
    wave: {
        id: number;
        ulid: string;
        wave_number: string;
        status: string;
        picking_mode: string;
        released_at: string | null;
        warehouse?: { id: number; ulid: string; code: string; name: string };
        staging_bin?: { id: number; ulid: string; code: string } | null;
    };
    generated_at: string;
    tasks: Array<
        PickWaveTask & {
            source_bin?: {
                id: number;
                ulid: string;
                code: string;
                barcode: string | null;
                zone: string | null;
                rack: string | null;
            } | null;
        }
    >;
    totals: {
        tasks: number;
        allocations: number;
        requested_qty: string;
        picked_qty: string;
    };
};

export type EligibleDeliveryOrder = {
    id: number;
    ulid: string;
    delivery_number: string;
    delivery_date: string;
    customer_name: string | null;
    item_count: number;
};
