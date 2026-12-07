import { ATTENDANCE_STATUSES } from '@/types/hr-attendance';
import * as z from 'zod';

const DATE_PATTERN = /^\d{4}-\d{2}-\d{2}$/;
const OPTIONAL_TIME_PATTERN = /^(\d{2}:\d{2})?$/;
const TIME_PATTERN = /^\d{2}:\d{2}$/;
const INTEGER_PATTERN = /^\d+$/;

const dateField = z.string().regex(DATE_PATTERN, {
    message: 'validation.hr_attendance.date_required',
});

const optionalTime = z.string().regex(OPTIONAL_TIME_PATTERN, {
    message: 'validation.hr_attendance.time_invalid',
});

const requiredTime = z.string().regex(TIME_PATTERN, {
    message: 'validation.hr_attendance.time_required',
});

const minutesField = (max: number) =>
    z
        .string()
        .regex(INTEGER_PATTERN, {
            message: 'validation.hr_attendance.minutes_invalid',
        })
        .refine((value) => Number(value) <= max, {
            message: 'validation.hr_attendance.minutes_invalid',
        });

export const attendanceFormSchema = z.object({
    employee_id: z.string().min(1, {
        message: 'validation.hr_attendance.employee_required',
    }),
    branch_id: z.string().min(1, {
        message: 'validation.hr_attendance.branch_required',
    }),
    work_shift_id: z.string(),
    attendance_date: dateField,
    status: z.enum(ATTENDANCE_STATUSES, {
        message: 'validation.hr_attendance.status_required',
    }),
    clock_in: optionalTime,
    clock_out: optionalTime,
    notes: z.string().max(2000),
});

export type AttendanceFormData = z.infer<typeof attendanceFormSchema>;

export const attendanceBulkSchema = z.object({
    branch_id: z.string().min(1, {
        message: 'validation.hr_attendance.branch_required',
    }),
    work_shift_id: z.string(),
    attendance_date: dateField,
    status: z.enum(ATTENDANCE_STATUSES, {
        message: 'validation.hr_attendance.status_required',
    }),
    clock_in: optionalTime,
    clock_out: optionalTime,
});

export type AttendanceBulkFormData = z.infer<typeof attendanceBulkSchema>;

export const workShiftFormSchema = z.object({
    code: z
        .string()
        .trim()
        .min(1, { message: 'validation.hr_attendance.code_required' })
        .max(32),
    name: z
        .string()
        .trim()
        .min(1, { message: 'validation.hr_attendance.name_required' })
        .max(120),
    start_time: requiredTime,
    end_time: requiredTime,
    break_minutes: minutesField(480),
    late_grace_minutes: minutesField(240),
    early_leave_grace_minutes: minutesField(240),
    is_active: z.boolean(),
});

export type WorkShiftFormData = z.infer<typeof workShiftFormSchema>;

export const publicHolidayFormSchema = z
    .object({
        holiday_date: dateField,
        name: z
            .string()
            .trim()
            .min(1, { message: 'validation.hr_attendance.name_required' })
            .max(150),
        is_national: z.boolean(),
        branch_id: z.string(),
        is_cuti_bersama: z.boolean(),
        notes: z.string().max(255),
    })
    .refine((value) => value.is_national || value.branch_id !== '', {
        path: ['branch_id'],
        message: 'validation.hr_attendance.branch_required',
    });

export type PublicHolidayFormData = z.infer<typeof publicHolidayFormSchema>;
