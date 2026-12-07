import {
    translatedOptions,
    type SelectOption,
} from '@/components/common/filters';

export const ATTENDANCE_ENDPOINT = '/api/attendance-records';
export const ATTENDANCE_QUERY_KEY = ['attendance-records'];
export const SHIFT_ENDPOINT = '/api/work-shifts';
export const SHIFT_QUERY_KEY = ['work-shifts'];
export const HOLIDAY_ENDPOINT = '/api/public-holidays';
export const HOLIDAY_QUERY_KEY = ['public-holidays'];

/** Label berkunci `page.hr_attendance.<key>` dengan fallback bahasa Inggris. */
export function hrLabel(key: string, fallback: string) {
    return { key: `page.hr_attendance.${key}`, fallback };
}

export const ATTENDANCE_STATUS_OPTIONS: SelectOption[] = translatedOptions(
    'page.hr_attendance.status.',
    [
        ['present', 'Present'],
        ['late', 'Late'],
        ['absent', 'Absent'],
        ['leave', 'Leave'],
        ['holiday', 'Holiday'],
        ['half_day', 'Half Day'],
    ],
);

/** Jam `HH:mm` dari string ISO 8601 (zona waktu aplikasi), tanpa konversi zona browser. */
export function isoClockTime(value: string | null | undefined): string {
    const match = /T(\d{2}:\d{2})/.exec(value ?? '');
    return match?.[1] ?? '-';
}

/** Durasi menit menjadi `j:mm`, mis. 492 -> `8:12`. */
export function formatMinutesAsClock(minutes: number | null | undefined) {
    const total = Math.max(0, Math.trunc(minutes ?? 0));
    const mm = String(total % 60).padStart(2, '0');
    return `${Math.floor(total / 60)}:${mm}`;
}

/** Status tanpa jam kerja: jam masuk/pulang tidak dikirim. */
const STATUSES_WITHOUT_CLOCK = new Set(['absent', 'leave', 'holiday']);

/** Gabungkan tanggal `YYYY-MM-DD` dan jam `HH:mm` menjadi datetime; kosong -> null. */
export function combineDateTime(date: string, time: string): string | null {
    return time ? `${date}T${time}:00` : null;
}

/** Jam masuk/pulang siap kirim sesuai status (alpa/cuti/libur -> null). */
export function clockPayload(values: {
    attendance_date: string;
    status: string;
    clock_in: string;
    clock_out: string;
}): { clock_in_at: string | null; clock_out_at: string | null } {
    if (STATUSES_WITHOUT_CLOCK.has(values.status)) {
        return { clock_in_at: null, clock_out_at: null };
    }
    return {
        clock_in_at: combineDateTime(values.attendance_date, values.clock_in),
        clock_out_at: combineDateTime(values.attendance_date, values.clock_out),
    };
}

/** Enam bulan terakhir sampai bulan ini sebagai opsi filter `YYYY-MM`. */
export function recentMonthOptions(
    locale: string,
    count = 12,
    now = new Date(),
): SelectOption[] {
    return Array.from({ length: count }, (_, offset) => {
        const date = new Date(
            Date.UTC(now.getFullYear(), now.getMonth() - offset, 1),
        );
        const value = `${date.getUTCFullYear()}-${String(date.getUTCMonth() + 1).padStart(2, '0')}`;
        return {
            value,
            label: new Intl.DateTimeFormat(locale, {
                month: 'long',
                year: 'numeric',
                timeZone: 'UTC',
            }).format(date),
        };
    });
}
