import * as z from 'zod';

export const PTKP_STATUSES = [
    'TK/0',
    'TK/1',
    'TK/2',
    'TK/3',
    'K/0',
    'K/1',
    'K/2',
    'K/3',
    'K/I/0',
    'K/I/1',
    'K/I/2',
    'K/I/3',
] as const;
export const MARITAL_STATUSES = [
    'single',
    'married',
    'divorced',
    'widowed',
] as const;
export const TAX_METHODS = ['gross', 'gross_up'] as const;
export const JKK_GROUPS = [
    'very_low',
    'low',
    'medium',
    'high',
    'very_high',
] as const;

const piiInput = z
    .string()
    .max(64, { message: 'validation.hr_profile.pii_invalid' })
    .regex(/^[0-9.\-\s/]*$/, {
        message: 'validation.hr_profile.pii_invalid',
    });

export const employeeHrProfileSchema = z.object({
    ptkp_status: z.enum(PTKP_STATUSES),
    marital_status: z.enum(MARITAL_STATUSES),
    dependents_count: z
        .string()
        .regex(/^\d+$/, { message: 'validation.hr_profile.dependents_invalid' })
        .refine((value) => Number(value) <= 10, {
            message: 'validation.hr_profile.dependents_invalid',
        }),
    tax_calculation_method: z.enum(TAX_METHODS),
    jkk_risk_group: z.enum(JKK_GROUPS),
    is_bpjs_kesehatan_enrolled: z.boolean(),
    is_bpjs_ketenagakerjaan_enrolled: z.boolean(),
    bank_name: z.string().max(100),
    bank_branch: z.string().max(100),
    bank_account_holder: z.string().max(150),
    nik: piiInput,
    npwp_16: piiInput,
    bpjs_kesehatan_no: piiInput,
    bpjs_ketenagakerjaan_no: piiInput,
    bank_account_number: piiInput,
});

export type EmployeeHrProfileFormData = z.infer<typeof employeeHrProfileSchema>;
