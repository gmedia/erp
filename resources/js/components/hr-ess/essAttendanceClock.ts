import { type EssAttendanceRecord } from '@/types/hr-ess';

/**
 * Record yang relevan untuk tombol Clock-In/Out: absensi hari ini, atau absensi
 * KEMARIN yang belum ditutup (shift malam lewat tengah malam). Record belum ditutup
 * yang lebih lama tidak dianggap shift aktif: server hanya mengizinkan clock-out
 * untuk hari ini/kemarin, sehingga menganggapnya aktif akan mengunci Clock-in.
 */
export function resolveOpenRecord(
    records: EssAttendanceRecord[],
    today: string,
    yesterday: string,
): EssAttendanceRecord | null {
    const todayRecord = records.find((row) => row.attendance_date === today);
    if (todayRecord) {
        return todayRecord;
    }

    return (
        records.find(
            (row) =>
                row.attendance_date === yesterday &&
                Boolean(row.clock_in_at) &&
                !row.clock_out_at,
        ) ?? null
    );
}
