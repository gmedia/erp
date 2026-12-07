import * as z from 'zod';

const TIME_PATTERN = /^\d{2}:\d{2}$/;
const DATE_PATTERN = /^\d{4}-\d{2}-\d{2}$/;
const DAY_TYPES = [
    'workday',
    'weekend_5day',
    'weekend_6day',
    'holiday',
] as const;

const overtimeRequestBaseSchema = z.object({
    employee_id: z.string().min(1, {
        message: 'validation.hr_overtime.employee_required',
    }),
    branch_id: z.string().optional().nullable(),
    overtime_date: z.string().regex(DATE_PATTERN, {
        message: 'validation.hr_overtime.date_required',
    }),
    start_time: z.string().regex(TIME_PATTERN, {
        message: 'validation.hr_overtime.time_required',
    }),
    end_time: z.string().regex(TIME_PATTERN, {
        message: 'validation.hr_overtime.time_required',
    }),
    is_overnight: z.boolean(),
    day_type: z.enum(DAY_TYPES, {
        message: 'validation.hr_overtime.day_type_required',
    }),
    reason: z
        .string()
        .trim()
        .min(1, { message: 'validation.hr_overtime.reason_required' })
        .max(1000),
});

/**
 * `requireBranch` = pengguna global (tanpa cabang terkunci): `branch_id` wajib terisi
 * angka valid > 0 agar tidak pernah terkirim `0`/NaN ke API.
 */
export function createOvertimeRequestFormSchema(requireBranch: boolean) {
    return overtimeRequestBaseSchema.superRefine((data, ctx) => {
        if (!requireBranch) {
            return;
        }

        const branchId = Number(data.branch_id);
        if (!data.branch_id || !Number.isInteger(branchId) || branchId < 1) {
            ctx.addIssue({
                code: 'custom',
                path: ['branch_id'],
                message: 'validation.hr_overtime.branch_required',
            });
        }
    });
}

export type OvertimeRequestFormData = z.infer<typeof overtimeRequestBaseSchema>;

export const overtimeRejectSchema = z.object({
    reason: z
        .string()
        .trim()
        .min(1, { message: 'validation.hr_overtime.reject_reason_required' })
        .max(1000),
});

export type OvertimeRejectFormData = z.infer<typeof overtimeRejectSchema>;

const isIntInRange = (value: string, min: number, max: number) => {
    const parsed = Number(value);
    return Number.isInteger(parsed) && parsed >= min && parsed <= max;
};

export const overtimeRateConfigFormSchema = z
    .object({
        day_type: z.enum(DAY_TYPES, {
            message: 'validation.hr_overtime.day_type_required',
        }),
        hour_tier_from: z
            .string()
            .regex(/^\d{1,2}$/, {
                message: 'validation.hr_overtime.tier_invalid',
            })
            .refine((value) => isIntInRange(value, 1, 12), {
                message: 'validation.hr_overtime.tier_invalid',
            }),
        hour_tier_to: z
            .string()
            .regex(/^\d{0,2}$/, {
                message: 'validation.hr_overtime.tier_invalid',
            })
            .optional()
            .nullable(),
        multiplier: z
            .string()
            .regex(/^\d{1,4}(\.\d{1,2})?$/, {
                message: 'validation.hr_overtime.multiplier_invalid',
            })
            .refine((value) => Number(value) >= 1, {
                message: 'validation.hr_overtime.multiplier_invalid',
            }),
        hourly_divisor: z
            .string()
            .regex(/^\d{1,3}$/, {
                message: 'validation.hr_overtime.divisor_invalid',
            })
            .refine((value) => isIntInRange(value, 1, 999), {
                message: 'validation.hr_overtime.divisor_invalid',
            }),
        effective_from: z.string().regex(DATE_PATTERN, {
            message: 'validation.hr_overtime.date_required',
        }),
        effective_to: z
            .string()
            .regex(/^(\d{4}-\d{2}-\d{2})?$/, {
                message: 'validation.hr_overtime.date_required',
            })
            .optional()
            .nullable(),
        is_active: z.boolean(),
    })
    .superRefine((data, ctx) => {
        if (
            data.hour_tier_to &&
            Number(data.hour_tier_to) < Number(data.hour_tier_from)
        ) {
            ctx.addIssue({
                code: 'custom',
                path: ['hour_tier_to'],
                message: 'validation.hr_overtime.tier_range_invalid',
            });
        }

        if (data.effective_to && data.effective_to < data.effective_from) {
            ctx.addIssue({
                code: 'custom',
                path: ['effective_to'],
                message: 'validation.hr_overtime.effective_range_invalid',
            });
        }
    });

export type OvertimeRateConfigFormData = z.infer<
    typeof overtimeRateConfigFormSchema
>;
