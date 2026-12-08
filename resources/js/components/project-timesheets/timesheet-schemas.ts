import { blankToNull, idOrNull } from '@/components/projects/project-schemas';
import * as z from 'zod';
import type {
    TimesheetEntryItem,
    TimesheetItem,
    TimesheetPayload,
} from './timesheet-types';
import {
    currentWeekStart,
    dayIndexOf,
    DAYS_IN_WEEK,
    isMonday,
    weekDates,
} from './timesheet-week';

const HOURS_PATTERN = /^\d{1,2}([.,]\d{1,2})?$/;
const MAX_DAILY_HOURS = 24;

/** Radix Select tidak menerima nilai kosong; sentinel ini dipetakan ke `null` saat simpan. */
export const NO_TASK = 'none';

const hoursCell = z
    .string()
    .trim()
    .refine(
        (value) =>
            value === '' ||
            (HOURS_PATTERN.test(value) &&
                Number(value.replace(',', '.')) <= MAX_DAILY_HOURS),
        { message: 'validation.project_timesheets.hours_invalid' },
    );

export const timesheetRowSchema = z.object({
    project_id: z.string().regex(/^[1-9]\d*$/, {
        message: 'validation.project_timesheets.project_required',
    }),
    /** ULID proyek terpilih: dipakai untuk memuat tugas WBS-nya (bukan dikirim ke API). */
    project_ulid: z.string(),
    project_label: z.string(),
    project_task_id: z.string(),
    task_label: z.string(),
    is_billable: z.boolean(),
    description: z.string().max(2000),
    hours: z.array(hoursCell).length(DAYS_IN_WEEK),
});

export function createTimesheetFormSchema(requireEmployee: boolean) {
    return z.object({
        employee_id: z
            .string()
            .refine((value) => !requireEmployee || /^[1-9]\d*$/.test(value), {
                message: 'validation.project_timesheets.employee_required',
            }),
        week_start_date: z.string().refine(isMonday, {
            message: 'validation.project_timesheets.week_start_not_monday',
        }),
        notes: z.string().max(2000),
        strict_attendance: z.boolean(),
        rows: z.array(timesheetRowSchema),
    });
}

export type TimesheetRowData = z.infer<typeof timesheetRowSchema>;
export type TimesheetFormData = z.infer<
    ReturnType<typeof createTimesheetFormSchema>
>;

export function emptyRow(): TimesheetRowData {
    return {
        project_id: '',
        project_ulid: '',
        project_label: '',
        project_task_id: NO_TASK,
        task_label: '',
        is_billable: true,
        description: '',
        hours: Array.from({ length: DAYS_IN_WEEK }, () => ''),
    };
}

/** "8", "7,5" atau "7.50" -> 7.5; sel kosong/tak valid -> 0. */
export function parseHours(value: string): number {
    const parsed = Number(value.trim().replace(',', '.'));

    return Number.isFinite(parsed) && parsed > 0 ? parsed : 0;
}

export function formatHoursValue(value: number): string {
    return Number.isInteger(value)
        ? String(value)
        : String(Math.round(value * 100) / 100);
}

/** Total jam per hari (indeks 0 = Senin) dari seluruh baris grid. */
export function dailyTotals(rows: TimesheetRowData[]): number[] {
    const totals = Array.from({ length: DAYS_IN_WEEK }, () => 0);
    for (const row of rows) {
        row.hours.forEach((cell, index) => {
            totals[index] = (totals[index] ?? 0) + parseHours(cell);
        });
    }

    return totals.map((total) => Math.round(total * 100) / 100);
}

function rowKey(entry: TimesheetEntryItem): string {
    return [
        entry.project_id,
        entry.project_task_id ?? '',
        entry.is_billable ? 1 : 0,
        entry.description ?? '',
    ].join('|');
}

/** Kelompokkan entri API menjadi baris grid (proyek + tugas + billable + catatan). */
export function rowsFromEntries(
    weekStart: string,
    entries: TimesheetEntryItem[],
): TimesheetRowData[] {
    const groups = new Map<string, TimesheetRowData>();

    for (const entry of entries) {
        const day = dayIndexOf(weekStart, entry.work_date);
        if (day < 0) continue;

        const key = rowKey(entry);
        let row = groups.get(key);
        if (!row) {
            row = {
                ...emptyRow(),
                project_id: String(entry.project_id),
                project_ulid: entry.project?.ulid ?? '',
                project_label: entry.project
                    ? `${entry.project.project_number} · ${entry.project.name}`
                    : '',
                project_task_id:
                    entry.project_task_id === null
                        ? NO_TASK
                        : String(entry.project_task_id),
                task_label: entry.task
                    ? `${entry.task.code} · ${entry.task.name}`
                    : '',
                is_billable: entry.is_billable,
                description: entry.description ?? '',
            };
            groups.set(key, row);
        }
        row.hours[day] = formatHoursValue(
            parseHours(row.hours[day] ?? '') + parseHours(String(entry.hours)),
        );
    }

    return [...groups.values()];
}

export function getTimesheetDefaults(
    entity?: TimesheetItem | null,
): TimesheetFormData {
    if (!entity) {
        return {
            employee_id: '',
            week_start_date: currentWeekStart(),
            notes: '',
            strict_attendance: false,
            rows: [emptyRow()],
        };
    }

    const rows = rowsFromEntries(entity.week_start_date, entity.entries);

    return {
        employee_id: String(entity.employee_id),
        week_start_date: entity.week_start_date,
        notes: entity.notes ?? '',
        strict_attendance: false,
        rows: rows.length > 0 ? rows : [emptyRow()],
    };
}

export type PayloadError = 'no_entries' | 'daily_hours_exceeded';

/** Ubah grid menjadi payload API; mengembalikan galat klien bila tidak ada jam atau satu hari > 24 jam. */
export function buildTimesheetPayload(
    values: TimesheetFormData,
    includeEmployee: boolean,
): { payload: TimesheetPayload } | { error: PayloadError } {
    const dates = weekDates(values.week_start_date);
    const entries: TimesheetPayload['entries'] = [];

    for (const row of values.rows) {
        row.hours.forEach((cell, index) => {
            const hours = parseHours(cell);
            if (hours <= 0 || !dates[index]) return;

            entries.push({
                project_id: Number(row.project_id),
                project_task_id: idOrNull(row.project_task_id),
                work_date: dates[index],
                hours: formatHoursValue(hours),
                is_billable: row.is_billable,
                description: blankToNull(row.description),
            });
        });
    }

    if (entries.length === 0) return { error: 'no_entries' };
    if (dailyTotals(values.rows).some((total) => total > MAX_DAILY_HOURS)) {
        return { error: 'daily_hours_exceeded' };
    }

    const payload: TimesheetPayload = {
        week_start_date: values.week_start_date,
        notes: blankToNull(values.notes),
        strict_attendance: values.strict_attendance,
        entries,
    };
    if (includeEmployee) payload.employee_id = Number(values.employee_id);

    return { payload };
}
