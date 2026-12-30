import { BaseEntity } from './entity';

export interface ProductVariantOption {
    name: string;
    values: string[];
}

export type ProductVariantCombination = Array<{
    option: string;
    value: string;
}>;

export interface ProductVariantSibling {
    ulid: string;
    code: string;
    name: string;
    combination: ProductVariantCombination;
    status: Product['status'];
}

export interface Product extends BaseEntity {
    ulid: string;
    code: string;
    name: string;
    description: string | null;
    type:
        | 'raw_material'
        | 'work_in_progress'
        | 'finished_good'
        | 'purchased_good'
        | 'service';
    category: {
        id: number;
        name: string;
    };
    unit: {
        id: number;
        name: string;
        symbol: string | null;
    };
    unit_conversions?: Array<{
        unit_id: number;
        unit_name: string;
        factor: string;
    }>;
    variant_group?: {
        ulid: string;
        name: string;
        options: ProductVariantOption[];
    } | null;
    variant_combination?: ProductVariantCombination | null;
    /** Varian lain di grup yang sama; hanya ada di endpoint detail. */
    variants?: ProductVariantSibling[];
    branch: {
        id: number;
        name: string;
    } | null;
    cost: string;
    selling_price: string;
    billing_model: 'one_time' | 'subscription' | 'both';
    status: 'active' | 'inactive' | 'discontinued';
    notes: string | null;
}

export interface ProductFormData {
    code: string;
    name: string;
    description?: string;
    type:
        | 'raw_material'
        | 'work_in_progress'
        | 'finished_good'
        | 'purchased_good'
        | 'service';
    product_category_id: string;
    unit_id: string;
    unit_conversions?: Array<{ unit_id: string; factor: string }>;
    branch_id?: string;
    cost: string;
    selling_price: string;
    billing_model: 'one_time' | 'subscription' | 'both';
    status: 'active' | 'inactive' | 'discontinued';
    notes?: string;
}
