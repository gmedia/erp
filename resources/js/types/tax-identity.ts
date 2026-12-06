/**
 * Identitas pajak pada master pelanggan, pemasok, dan cabang (blueprint T1A §3.1).
 * Semua field nullable: data v1.4.0 tetap valid. Panjang digit divalidasi di backend.
 */
export interface PartyTaxIdentity {
    npwp_16: string | null;
    nik: string | null;
    nitku_22: string | null;
    is_pkp: boolean;
    pkp_number: string | null;
    pkp_registered_at: string | null;
    tax_address: string | null;
}

export interface PartyTaxIdentityFormData {
    npwp_16: string;
    nik: string;
    nitku_22: string;
    is_pkp: boolean;
    pkp_number: string;
    pkp_registered_at: string;
    tax_address: string;
}

export interface BranchTaxIdentity {
    npwp_16: string | null;
    nitku_22: string | null;
    is_pkp: boolean;
    tax_office_code: string | null;
    tax_address: string | null;
}

export interface BranchTaxIdentityFormData {
    npwp_16: string;
    nitku_22: string;
    is_pkp: boolean;
    tax_office_code: string;
    tax_address: string;
}
