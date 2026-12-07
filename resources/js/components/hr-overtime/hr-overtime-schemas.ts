import * as z from 'zod';

const TIME_PATTERN = /^\d{2}:\d{2}$/;
const DATE_PATTERN = /^\d{4}-\d{2}-\d{2}$/;
const DAY_TYPES = [
    'workday',
    'weekend_5day',
    'weekend_6day',
    'holiday',
] as const;

export const overtimeRequestFormSchema = z.object({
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

export type OvertimeRequestFormData = z.infer<typeof overtimeRequestFormSchema>;

export const overtimeRejectSchema = z.object({
    reason: z
        .string()
        .trim()
        .min(1, { message: 'validation.hr_overtime.reject_reason_required' })
        .max(1000),
});

export type OvertimeRejectFormData = z.infer<typeof overtimeRejectSchema>;

export const overtimeRateConfigFormSchema = z.object({
    day_type: z.enum(DAY_TYPES, {
        message: 'validation.hr_overtime.day_type_required',
    }),
    hour_tier_from: z
        .string()
        .regex(/^\d{1,2}$/, { message: 'validation.hr_overtime.tier_invalid' }),
    hour_tier_to: z
        .string()
        .regex(/^\d{0,2}$/, { message: 'validation.hr_overtime.tier_invalid' })
        .optional()
        .nullable(),
    multiplier: z.string().regex(/^\d{1,4}(\.\d{1,2})?$/, {
        message: 'validation.hr_overtime.multiplier_invalid',
    }),
    hourly_divisor: z.string().regex(/^\d{1,3}$/, {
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
});

export type OvertimeRateConfigFormData = z.infer<
    typeof overtimeRateConfigFormSchema
>;
