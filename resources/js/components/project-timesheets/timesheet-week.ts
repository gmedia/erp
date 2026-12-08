import {
    addDays,
    differenceInCalendarDays,
    format,
    getDay,
    isValid,
    parseISO,
    startOfWeek,
} from 'date-fns';

export const DAYS_IN_WEEK = 7;
const ISO_DATE = 'yyyy-MM-dd';
const ISO_PATTERN = /^\d{4}-\d{2}-\d{2}$/;

/** Senin pada minggu berjalan (yyyy-MM-dd). */
export function currentWeekStart(): string {
    return format(startOfWeek(new Date(), { weekStartsOn: 1 }), ISO_DATE);
}

export function isMonday(value: string): boolean {
    if (!ISO_PATTERN.test(value)) return false;
    const parsed = parseISO(value);

    return isValid(parsed) && getDay(parsed) === 1;
}

/** Tujuh tanggal (Senin–Minggu); kosong bila tanggal awal tidak valid. */
export function weekDates(weekStart: string): string[] {
    if (!ISO_PATTERN.test(weekStart)) return [];
    const start = parseISO(weekStart);
    if (!isValid(start)) return [];

    return Array.from({ length: DAYS_IN_WEEK }, (_, index) =>
        format(addDays(start, index), ISO_DATE),
    );
}

/** Indeks hari (0 = Senin) dari `workDate` terhadap awal minggu; -1 bila di luar minggu. */
export function dayIndexOf(weekStart: string, workDate: string): number {
    if (!ISO_PATTERN.test(weekStart) || !ISO_PATTERN.test(workDate)) return -1;
    const index = differenceInCalendarDays(
        parseISO(workDate),
        parseISO(weekStart),
    );

    return index >= 0 && index < DAYS_IN_WEEK ? index : -1;
}

/** `dd/MM` ringkas untuk header kolom hari. */
export function shortDate(value: string): string {
    return ISO_PATTERN.test(value) ? format(parseISO(value), 'dd/MM') : '';
}
