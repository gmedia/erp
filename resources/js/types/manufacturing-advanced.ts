export type ManufacturingBranchRef = {
    id: number;
    name: string;
};

export type ManufacturingNamedRef = {
    id: number;
    name: string;
};

export type ManufacturingCodedRef = ManufacturingNamedRef & {
    code: string;
};

export type ManufacturingPaginatedResponse<T> = {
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

export type WorkCenter = {
    id: number;
    ulid: string;
    company_id: number | null;
    branch_id: number | null;
    branch: ManufacturingBranchRef | null;
    code: string;
    name: string;
    description: string | null;
    capacity_hours_per_day: string;
    working_days_per_week: number;
    efficiency_pct: string;
    setup_rate_per_hour: string;
    run_rate_per_hour: string;
    overhead_rate_per_hour: string;
    is_active: boolean;
    created_at: string | null;
    updated_at: string | null;
};

export type BomRoutingOperation = {
    id: number;
    sequence: number;
    work_center_id: number;
    work_center: {
        id: number;
        ulid: string;
        code: string;
        name: string;
    };
    operation_name: string;
    setup_minutes: string;
    run_minutes_per_unit: string;
    notes: string | null;
};

export type BomRouting = {
    id: number;
    ulid: string;
    company_id: number | null;
    bill_of_material_id: number;
    bill_of_material: {
        id: number;
        bom_version_id: number;
        finished_product_id: number;
        raw_material_id: number;
        bom_version: {
            id: number;
            ulid: string;
            bom_header_id: number;
            standard_batch_size: string;
        };
    };
    code: string;
    name: string;
    is_default: boolean;
    is_active: boolean;
    notes: string | null;
    standard_batch_size: string;
    standard_cost_per_unit: string;
    standard_setup_cost: string;
    standard_cost_for_batch: string;
    operations: BomRoutingOperation[];
    created_at: string | null;
    updated_at: string | null;
};

export type BomRoutingOperationInput = {
    sequence: number;
    work_center_id: number;
    operation_name: string;
    setup_minutes: string;
    run_minutes_per_unit: string;
    notes: string | null;
};

export type CrpOrderEvidence = {
    production_order_ulid: string;
    order_number: string;
    hours: string;
};

export type CrpWorkCenterRow = {
    work_center_id: number;
    work_center_ulid: string;
    code: string;
    name: string;
    branch_id: number | null;
    available_hours: string;
    planned_load_hours: string;
    utilization_pct: string;
    is_overloaded: boolean;
    overload_hours: string;
    orders: CrpOrderEvidence[];
};

export type CrpResult = {
    period: {
        start_date: string;
        end_date: string;
        days: number;
    };
    summary: {
        total_work_centers: number;
        overloaded_work_centers: number;
        total_available_hours: string;
        total_planned_load_hours: string;
        overall_utilization_pct: string;
    };
    work_centers: CrpWorkCenterRow[];
};

export type QcPlanCriterion = {
    label: string;
    required?: boolean;
};

export type QcInspectionPlan = {
    id: number;
    ulid: string;
    company_id: number | null;
    branch_id: number | null;
    code: string;
    name: string;
    stage: string;
    product_id: number | null;
    product_category_id: number | null;
    criteria: QcPlanCriterion[];
    is_active: boolean;
    notes: string | null;
    branch: ManufacturingBranchRef | null;
    product: ManufacturingCodedRef | null;
    product_category: ManufacturingNamedRef | null;
    created_at: string | null;
    updated_at: string | null;
};

export type QcInspectionResult = {
    label: string;
    result: 'pass' | 'fail' | 'na';
    notes?: string | null;
};

export type QcInspection = {
    id: number;
    ulid: string;
    company_id: number | null;
    branch_id: number | null;
    qc_inspection_plan_id: number | null;
    inspection_number: string;
    source_type: 'goods_receipt' | 'production_order';
    source_id: number;
    product_id: number;
    product_lot_id: number | null;
    inspected_qty: string;
    passed_qty: string;
    failed_qty: string;
    compliance_pct: string;
    status: string;
    inspector_user_id: number | null;
    inspected_at: string | null;
    results: QcInspectionResult[] | null;
    notes: string | null;
    branch: ManufacturingBranchRef | null;
    plan: {
        id: number;
        ulid: string;
        code: string;
        name: string;
        stage: string;
    } | null;
    product: ManufacturingCodedRef | null;
    product_lot: {
        id: number;
        ulid: string;
        lot_number: string;
        status: string;
    } | null;
    inspector: ManufacturingNamedRef | null;
    created_at: string | null;
    updated_at: string | null;
};

export type SubcontractOrderItem = {
    id: number;
    product_id: number;
    product: {
        id: number;
        code: string;
        name: string;
        tracking_mode?: string | null;
    };
    unit: {
        id: number;
        name: string;
        symbol: string | null;
    } | null;
    quantity_sent: string;
    quantity_returned: string;
    quantity_scrap: string;
    quantity_remaining: string;
    unit_cost: string;
    notes: string | null;
};

export type SubcontractOrder = {
    id: number;
    ulid: string;
    order_number: string;
    status: string;
    company_id: number | null;
    company: ManufacturingNamedRef | null;
    branch_id: number | null;
    branch: ManufacturingBranchRef | null;
    supplier_id: number;
    supplier: {
        id: number;
        name: string;
        email: string | null;
    };
    bill_of_material_id: number | null;
    bill_of_material: {
        id: number;
        finished_product: ManufacturingCodedRef;
        raw_material: ManufacturingCodedRef;
        quantity: string;
    } | null;
    production_order_id: number | null;
    production_order: {
        id: number;
        ulid: string;
        order_number: string;
        status: string;
    } | null;
    issued_at: string | null;
    due_date: string | null;
    notes: string | null;
    items: SubcontractOrderItem[];
    totals: {
        quantity_sent: string;
        quantity_returned: string;
        quantity_scrap: string;
        quantity_remaining: string;
        returned_percentage: string;
    };
    created_at: string | null;
    updated_at: string | null;
};

export type SubcontractOrderSummary = {
    total: number;
    draft: number;
    issued: number;
    in_progress: number;
    completed: number;
    cancelled: number;
};

export type ProductionCostVarianceRow = {
    order_ulid: string;
    order_number: string;
    product_code: string;
    product_name: string;
    status: string;
    branch_id: number | null;
    planned_qty: string;
    actual_qty: string;
    standard_material_cost: string;
    standard_labor_cost: string;
    standard_overhead_cost: string;
    standard_total_cost: string;
    actual_material_cost: string;
    actual_labor_cost: string;
    actual_overhead_cost: string;
    actual_total_cost: string;
    material_variance: string;
    labor_variance: string;
    overhead_variance: string;
    total_variance: string;
    is_unfavorable: boolean;
};

export type ProductionCostVarianceResult = {
    period: {
        start_date: string;
        end_date: string;
        days: number;
    };
    summary: {
        total_orders: number;
        unfavorable_orders: number;
        total_standard_cost: string;
        total_actual_cost: string;
        total_variance: string;
        variance_pct: string;
        labor_recorded: boolean;
    };
    assumptions: {
        actual_labor: string;
    };
    production_orders: ProductionCostVarianceRow[];
};
