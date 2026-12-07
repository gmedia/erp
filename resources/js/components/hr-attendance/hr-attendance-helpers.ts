import {
    translatedOptions,
    type SelectOption,
} from '@/components/common/filters';
import axiosInstance from '@/lib/axios';

export const ATTENDANCE_ENDPOINT = '/api/attendance-records';
export const ATTENDANCE_QUERY_KEY = ['attendance-records'];
export const ATTENDANCE_SUMMARY_QUERY_KEY = ['attendance-monthly-summary'];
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

interface EmployeePage {
    data: { id: number }[];
    meta?: { last_page?: number };
}

/** Seluruh id karyawan satu cabang; menelusuri semua halaman (bukan hanya halaman 1). */
export async function fetchBranchEmployeeIds(
    branchId: string,
): Promise<number[]> {
    const ids: number[] = [];
    let page = 1;
    let lastPage = 1;
    do {
        const { data } = await axiosInstance.get<EmployeePage>(
            '/api/employees',
            { params: { branch_id: branchId, per_page: 100, page } },
        );
        ids.push(...data.data.map((row) => row.id));
        lastPage = data.meta?.last_page ?? 1;
        page += 1;
    } while (page <= lastPage);

    return ids;
}
