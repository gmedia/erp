import type { BadgeVariant } from '@/components/ui/badge';

export type Translate = (
    key: string,
    params?: Record<string, string>,
) => string;

export const ui = (
    t: Translate,
    key: string,
    params?: Record<string, string>,
) => t(`leases.ui.${key}`, params);

export interface LeaseSchedule {
    id: number;
    ulid: string;
    lease_contract_id: number;
    contract_version: number;
    period_number: number;
    due_date: string;
    opening_liability: string;
    payment_amount: string;
    interest_amount: string;
    principal_reduction: string;
    closing_liability: string;
    rou_depreciation_amount: string;
    closing_rou_nbv: string;
    payment_functional: string;
    interest_functional: string;
    principal_functional: string;
    rou_depreciation_functional: string;
    closing_rou_nbv_functional: string;
    status: string;
}

export interface LeaseScheduleJournal {
    id: number;
    lease_schedule_id: number | null;
    lease_contract_id: number;
    journal_entry_id: number;
    book_code: string;
    posting_stage: string;
    journal_entry?: {
        id: number;
        entry_number?: string | null;
        status?: string | null;
        entry_date?: string | null;
        description?: string | null;
    } | null;
}

export function journalStatusLabel(
    t: Translate,
    status?: string | null,
): string {
    if (!status) {
        return '—';
    }

    const key = `leases.ui.detail.journal_status.${status}`;
    const translated = t(key);

    return translated === key ? status : translated;
}

export function scheduleStatusVariant(status: string): BadgeVariant {
    if (status === 'posted') return 'success';
    if (status === 'scheduled') return 'warning';

    return 'neutral';
}

export function journalBookVariant(bookCode: string): BadgeVariant {
    return bookCode === 'TAX' ? 'warning' : 'info';
}

/** Periode yang dibuka otomatis di ponsel: yang berikutnya harus diposting. */
export function initialOpenSchedule(
    schedules: ReadonlyArray<Pick<LeaseSchedule, 'ulid' | 'status'>>,
): string | undefined {
    return (
        schedules.find((schedule) => schedule.status === 'scheduled') ??
        schedules[0]
    )?.ulid;
}
