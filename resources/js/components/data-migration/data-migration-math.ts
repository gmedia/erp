import type { CutoverSimulatedJournal } from '@/types/data-migration';
import { formatNumber } from '@/utils/formatters';

/** Nol desimal tanpa konversi float (string bcmath `0.00`, `-0.00`, `0`). */
export function isZeroDecimal(value: string | number | null | undefined) {
    if (value === null || value === undefined || value === '') {
        return true;
    }

    return /^[-+]?0*(\.0*)?$/.test(String(value).trim());
}

export function formatAmount(value: string | number | null | undefined) {
    return formatNumber(value, {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });
}

function toCents(value: string | number | null | undefined): bigint {
    const text = String(value ?? '0').trim();
    const negative = text.startsWith('-');
    const [whole = '0', fraction = ''] = text.replace(/^[-+]/, '').split('.');
    const cents =
        BigInt(whole || '0') * 100n + BigInt(`${fraction}00`.slice(0, 2));

    return negative ? -cents : cents;
}

function fromCents(cents: bigint): string {
    const negative = cents < 0n;
    const digits = (negative ? -cents : cents).toString().padStart(3, '0');

    return `${negative ? '-' : ''}${digits.slice(0, -2)}.${digits.slice(-2)}`;
}

export interface BranchJournalTotals {
    branchId: number;
    debit: string;
    credit: string;
    balanced: boolean;
}

/**
 * Total debit/kredit jurnal simulasi per cabang (jumlah baris, bukan pembulatan float):
 * syarat gerbang commit adalah Dr = Cr di setiap cabang.
 */
export function branchJournalTotals(
    entries: CutoverSimulatedJournal[] | null | undefined,
): BranchJournalTotals[] {
    const totals = new Map<number, { debit: bigint; credit: bigint }>();

    for (const entry of entries ?? []) {
        for (const line of entry.lines ?? []) {
            const current = totals.get(line.branch_id) ?? {
                debit: 0n,
                credit: 0n,
            };

            current.debit += toCents(line.debit);
            current.credit += toCents(line.credit);
            totals.set(line.branch_id, current);
        }
    }

    return [...totals.entries()]
        .sort(([left], [right]) => left - right)
        .map(([branchId, { debit, credit }]) => ({
            branchId,
            debit: fromCents(debit),
            credit: fromCents(credit),
            balanced: debit === credit,
        }));
}
