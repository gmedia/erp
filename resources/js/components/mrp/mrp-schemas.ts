import * as z from 'zod';
import { DATE_PATTERN } from './mrp-helpers';

export const mrpRunFormSchema = z.object({
    horizon_date: z.string().regex(DATE_PATTERN, {
        message: 'validation.mrp.date_invalid',
    }),
    branch_id: z.string(),
    warehouse_id: z.string(),
    notes: z.string().max(1000),
});

export type MrpRunFormData = z.infer<typeof mrpRunFormSchema>;
