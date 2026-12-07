/** Fungsi murni jam absensi (diuji lewat `npm run test:frontend-unit`). */

/** Status tanpa jam kerja: jam masuk/pulang tidak dikirim. */
const STATUSES_WITHOUT_CLOCK = new Set(['absent', 'leave', 'holiday']);

/** Tambah `days` hari ke tanggal `YYYY-MM-DD` tanpa pengaruh zona waktu browser. */
export function addDaysToDate(date: string, days: number): string {
    const [year = 0, month = 1, day = 1] = date.split('-').map(Number);
    return new Date(Date.UTC(year, month - 1, day + days))
        .toISOString()
        .slice(0, 10);
}

/** Gabungkan tanggal `YYYY-MM-DD` dan jam `HH:mm` menjadi datetime; kosong -> null. */
export function combineDateTime(date: string, time: string): string | null {
    return time ? `${date}T${time}:00` : null;
}

/**
 * Jam masuk/pulang siap kirim sesuai status (alpa/cuti/libur -> null).
 * Shift malam (mis. 23:00-07:00): jam pulang lebih awal dari jam masuk berarti
 * pulang di hari berikutnya, sehingga `clock_out_at` dimajukan satu hari.
 */
export function clockPayload(values: {
    attendance_date: string;
    status: string;
    clock_in: string;
    clock_out: string;
}): { clock_in_at: string | null; clock_out_at: string | null } {
    if (STATUSES_WITHOUT_CLOCK.has(values.status)) {
        return { clock_in_at: null, clock_out_at: null };
    }
    const crossesMidnight =
        values.clock_in !== '' &&
        values.clock_out !== '' &&
        values.clock_out < values.clock_in;
    const outDate = crossesMidnight
        ? addDaysToDate(values.attendance_date, 1)
        : values.attendance_date;

    return {
        clock_in_at: combineDateTime(values.attendance_date, values.clock_in),
        clock_out_at: combineDateTime(outDate, values.clock_out),
    };
}
