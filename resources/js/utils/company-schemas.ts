import { z } from 'zod';

import { CONSOLIDATION_METHODS } from '@/types/company';

/** Sinkron dengan `AbstractCompanyRequest` (T4D-PR1): kolom desimal berupa string polos. */
export const companyFormSchema = z.object({
    code: z
        .string()
        .trim()
        .min(1, { message: 'validation.company.code_required' })
        .max(30)
        .regex(/^[A-Za-z0-9][A-Za-z0-9._-]*$/, {
            message: 'validation.company.code_format',
        }),
    name: z
        .string()
        .trim()
        .min(1, { message: 'validation.company.name_required' })
        .max(255),
    legal_name: z.string().trim().max(255),
    tax_id: z
        .string()
        .trim()
        .regex(/^(\d{16})?$/, { message: 'validation.company.tax_id_format' }),
    is_pkp: z.boolean(),
    base_currency_id: z.string(),
    parent_company_id: z.string(),
    ownership_percentage: z
        .string()
        .trim()
        .regex(/^\d{1,3}(\.\d{1,2})?$/, {
            message: 'validation.company.ownership_format',
        })
        .refine((value) => Number(value) <= 100, {
            message: 'validation.company.ownership_format',
        }),
    consolidation_method: z.enum(CONSOLIDATION_METHODS),
    acquisition_date: z.string(),
    acquisition_exchange_rate: z
        .string()
        .trim()
        .regex(/^(\d{1,12}(\.\d{1,6})?)?$/, {
            message: 'validation.company.rate_format',
        }),
    is_active: z.boolean(),
    portal_enabled: z.boolean(),
    logo_upload_id: z.string(),
});

export type CompanyFormData = z.infer<typeof companyFormSchema>;
