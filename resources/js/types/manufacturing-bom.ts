export type BomVersionStatus = 'draft' | 'active' | 'archived';

export interface BomNamedRef {
    id: number;
    name: string;
}

export interface BomProductRef extends BomNamedRef {
    code: string;
}

export interface BomLineItem {
    id: number;
    raw_material_id: number;
    raw_material: BomProductRef;
    quantity: string;
    waste_percentage: string;
    unit_id: number | null;
    unit: BomNamedRef | null;
    sequence: number;
    notes: string | null;
}

export interface BomVersionItem {
    id: number;
    ulid: string;
    version_number: number;
    status: BomVersionStatus;
    standard_batch_size: string;
    standard_overhead_cost: string;
    effective_from: string | null;
    effective_to: string | null;
    notes: string | null;
    has_attachment: boolean;
    lines: BomLineItem[];
}

export interface BomItem {
    id: number;
    ulid: string;
    code: string;
    name: string;
    description: string | null;
    is_active: boolean;
    company_id: number | null;
    finished_product_id: number;
    finished_product: BomProductRef;
    branch: BomNamedRef | null;
    active_version_number: number | null;
    versions_count: number;
    versions: BomVersionItem[];
}

export interface BomSummary {
    total_boms: number;
    active_versions: number;
    draft_versions: number;
    avg_components: string;
}

export interface BomExplodeNode {
    product_id: number;
    product_code: string;
    product_name: string;
    unit_id: number | null;
    level: number;
    base_quantity: string;
    waste_percentage: string;
    required_quantity: string;
    is_sub_assembly: boolean;
    unit_cost: string | null;
    material_cost: string;
    children: BomExplodeNode[];
}

export interface BomExplodeResult {
    bom: {
        ulid: string;
        code: string;
        name: string;
        finished_product_id: number;
        version_ulid: string;
        version_number: number;
        standard_batch_size: string;
        standard_overhead_cost: string;
    };
    quantity: string;
    tree: BomExplodeNode[];
    total_material_cost: string;
    overhead_cost: string;
    total_cost: string;
}

/** Produk pada hasil `/api/products` (dipakai AsyncSelect komponen BOM). */
export interface BomProductOption {
    id: number;
    code: string;
    name: string;
    type: string;
    unit?: { id: number | null; name: string | null } | null;
}
