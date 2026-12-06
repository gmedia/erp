import { BaseEntity } from './entity';

export type TaxCategory = 'vat' | 'withholding' | 'composite';

export type TaxType =
    | 'ppn_output'
    | 'ppn_input'
    | 'pph_23'
    | 'pph_4_2'
    | 'pph_22'
    | 'ppnbm';

export type TaxDppBasisType =
    | 'full_price'
    | 'dpp_nilai_lain'
    | 'custom_formula';

export interface TaxGroup extends BaseEntity {
    ulid: string;
    company_id: number | null;
    code: string;
    name: string;
    tax_category: TaxCategory;
    description: string | null;
    is_active: boolean;
}

export interface TaxGroupFormData {
    code: string;
    name: string;
    tax_category: TaxCategory;
    description: string;
    is_active: boolean;
}

export interface TaxGroupRef {
    id: number;
    ulid: string;
    code: string;
    name: string;
}

export interface AccountRef {
    id: number;
    code: string;
    name: string;
}

export interface TaxRule extends BaseEntity {
    ulid: string;
    company_id: number | null;
    tax_group_id: number;
    tax_group?: TaxGroupRef | null;
    code: string;
    name: string;
    tax_type: TaxType;
    tax_object_code: string | null;
    rate_percent: string;
    dpp_basis_type: TaxDppBasisType;
    dpp_multiplier: string;
    calculation_formula: Record<string, unknown> | null;
    is_inclusive: boolean;
    is_withholding: boolean;
    is_creditable: boolean;
    account_id: number;
    account?: AccountRef | null;
    effective_from: string;
    effective_to: string | null;
    is_active: boolean;
    consultant_approved_at: string | null;
    consultant_approved_by_name: string | null;
    consultant_license_ref: string | null;
    u6_verification_notes: string | null;
}

export interface TaxRuleFormData {
    tax_group_id: string;
    code: string;
    name: string;
    tax_type: TaxType;
    tax_object_code: string;
    rate_percent: string;
    dpp_basis_type: TaxDppBasisType;
    dpp_multiplier: string;
    is_inclusive: boolean;
    is_withholding: boolean;
    is_creditable: boolean;
    account_id: string;
    effective_from: string;
    effective_to: string;
    is_active: boolean;
}

export interface ApproveTaxRuleU6FormData {
    consultant_approved_by_name: string;
    consultant_license_ref: string;
    u6_verification_notes: string;
}
