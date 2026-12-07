import * as z from 'zod';

/** Form ajukan cuti ESS. Karyawan pengaju selalu dari sesi server, jadi tidak ada `employee_id`. */
export const essLeaveFormSchema = z
    .object({
        leave_type_id: z
            .string()
            .min(1, { message: 'validation.hr_leaves.leave_type_required' }),
        start_date: z
            .string()
            .min(1, { message: 'validation.hr_leaves.start_date_required' }),
        end_date: z
            .string()
            .min(1, { message: 'validation.hr_leaves.end_date_required' }),
        is_half_day: z.boolean(),
        reason: z
            .string()
            .min(1, { message: 'validation.hr_leaves.reason_required' })
            .max(2000),
        attachment_upload_id: z.string(),
    })
    .refine((data) => data.end_date >= data.start_date, {
        message: 'validation.hr_leaves.date_range_invalid',
        path: ['end_date'],
    });

const TIME_PATTERN = /^([01]\d|2[0-3]):[0-5]\d$/;

/** Form ajukan lembur ESS (tanggal yyyy-MM-dd, jam HH:mm). */
export const essOvertimeFormSchema = z.object({
    overtime_date: z
        .string()
        .min(1, { message: 'validation.hr_ess.overtime_date_required' }),
    start_time: z
        .string()
        .regex(TIME_PATTERN, { message: 'validation.hr_ess.time_invalid' }),
    end_time: z
        .string()
        .regex(TIME_PATTERN, { message: 'validation.hr_ess.time_invalid' }),
    is_overnight: z.boolean(),
    day_type: z
        .string()
        .min(1, { message: 'validation.hr_ess.day_type_required' }),
    reason: z
        .string()
        .min(1, { message: 'validation.hr_ess.reason_required' })
        .max(1000),
});
