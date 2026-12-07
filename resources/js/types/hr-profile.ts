export interface EmployeeHrProfile {
    id: number;
    ulid: string;
    employee_id: number;
    ptkp_status: string;
    marital_status: string;
    dependents_count: number;
    tax_calculation_method: string;
    jkk_risk_group: string;
    is_bpjs_kesehatan_enrolled: boolean;
    is_bpjs_ketenagakerjaan_enrolled: boolean;
    bank_name: string | null;
    bank_branch: string | null;
    bank_account_holder: string | null;
    nik_masked: string | null;
    npwp_16_masked: string | null;
    bpjs_kesehatan_no_masked: string | null;
    bpjs_ketenagakerjaan_no_masked: string | null;
    bank_account_number_masked: string | null;
    /** Nilai asli: hanya ada pada respons `?reveal=1`. */
    nik?: string | null;
    npwp_16?: string | null;
    bpjs_kesehatan_no?: string | null;
    bpjs_ketenagakerjaan_no?: string | null;
    bank_account_number?: string | null;
}

export const PII_FIELDS = [
    'nik',
    'npwp_16',
    'bpjs_kesehatan_no',
    'bpjs_ketenagakerjaan_no',
    'bank_account_number',
] as const;

export type PiiField = (typeof PII_FIELDS)[number];
