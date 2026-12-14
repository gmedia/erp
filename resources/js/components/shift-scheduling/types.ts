import type { ListPaginationMeta } from '@/components/common/list-table';

/**
 * Paginator Laravel mentah (`response()->json($paginator)`): field pagination berada di level atas.
 */
export type Paginated<T> = {
    data: T[];
} & ListPaginationMeta;

export function paginatorMeta<T>(
    response: Paginated<T> | undefined,
): ListPaginationMeta | undefined {
    if (response === undefined) {
        return undefined;
    }

    return {
        current_page: response.current_page,
        per_page: response.per_page,
        total: response.total,
        last_page: response.last_page,
        from: response.from,
        to: response.to,
    };
}

export type PatternDay = {
    day: number;
    is_off: boolean;
    work_shift_id: number | null;
};

export type ShiftPattern = {
    id: number;
    ulid: string;
    name: string;
    cycle_days: number;
    branch_id: number | null;
    pattern: PatternDay[];
    is_active: boolean;
};

export type ShiftRotation = {
    id: number;
    ulid: string;
    status: 'active' | 'ended';
    start_date: string;
    end_date: string | null;
    pattern?: { id: number; ulid: string; name: string } | null;
    employee?: { id: number; name: string } | null;
    employee_id: number;
    shift_pattern_id: number;
};

export type SwapStatus = 'pending' | 'approved' | 'rejected' | 'cancelled';

export type ShiftSwapRequest = {
    id: number;
    ulid: string;
    work_date: string;
    status: SwapStatus;
    reason: string;
    requester_employee_id: number;
    target_employee_id: number;
    requester?: { id: number; name: string } | null;
    target?: { id: number; name: string } | null;
    decided_at: string | null;
};

export type OvertimeRule = {
    id: number;
    ulid: string;
    work_shift_id: number | null;
    weekday_multiplier: string;
    weekend_multiplier: string;
    holiday_multiplier: string;
    min_minutes: number;
    is_active: boolean;
};

export type WorkShiftOption = {
    id: number;
    name: string;
};

/**
 * Hari siklus default: 1..cycleDays, semua bertipe kerja tanpa shift terpilih.
 * Dipakai editor siklus agar selalu tepat satu entri per hari.
 */
export function buildDefaultPattern(cycleDays: number): PatternDay[] {
    return Array.from({ length: cycleDays }, (_, index) => ({
        day: index + 1,
        is_off: false,
        work_shift_id: null,
    }));
}

/**
 * Samakan panjang pola dengan panjang siklus: pertahankan entri yang ada,
 * tambah entri kosong untuk hari baru, buang hari di luar siklus.
 */
export function resizePattern(
    current: PatternDay[],
    cycleDays: number,
): PatternDay[] {
    return Array.from({ length: cycleDays }, (_, index) => {
        const day = index + 1;
        const existing = current.find((entry) => entry.day === day);

        return existing ?? { day, is_off: false, work_shift_id: null };
    });
}

/** Tanggal selesai dari jumlah siklus: start + (cycles * cycleDays) - 1 hari. */
export function endDateFromCycles(
    startDate: string,
    cycles: number,
    cycleDays: number,
): string | null {
    if (!startDate || cycles < 1 || cycleDays < 1) {
        return null;
    }

    const start = new Date(`${startDate}T00:00:00Z`);

    if (Number.isNaN(start.getTime())) {
        return null;
    }

    const totalDays = cycles * cycleDays - 1;
    start.setUTCDate(start.getUTCDate() + totalDays);

    return start.toISOString().slice(0, 10);
}

/**
 * Pratinjau kalender sederhana: tanggal dari startDate sepanjang `days` hari,
 * dengan label hari siklus (1..cycleDays) dan status libur/kerja.
 */
export function previewSchedule(
    startDate: string,
    days: number,
    pattern: PatternDay[],
    cycleDays: number,
): Array<{
    date: string;
    cycleDay: number;
    isOff: boolean;
    workShiftId: number | null;
}> {
    if (!startDate || cycleDays < 1) {
        return [];
    }

    const start = new Date(`${startDate}T00:00:00Z`);

    if (Number.isNaN(start.getTime())) {
        return [];
    }

    const byDay = new Map(pattern.map((entry) => [entry.day, entry]));

    return Array.from({ length: days }, (_, offset) => {
        const current = new Date(start);
        current.setUTCDate(start.getUTCDate() + offset);
        const cycleDay = (offset % cycleDays) + 1;
        const entry = byDay.get(cycleDay);

        return {
            date: current.toISOString().slice(0, 10),
            cycleDay,
            isOff: entry?.is_off ?? false,
            workShiftId: entry?.work_shift_id ?? null,
        };
    });
}
