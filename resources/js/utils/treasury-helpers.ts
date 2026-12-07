import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import { format } from 'date-fns';

/** Tanggal hari ini (yyyy-MM-dd) untuk nilai awal formulir. */
export const todayIso = (): string => format(new Date(), 'yyyy-MM-dd');

const toCents = (value: string | number | null | undefined): number => {
    const n = Number(value ?? 0);

    // Input desimal parsial (mis. "1.") tidak boleh mengubah total menjadi NaN.
    return Number.isFinite(n) ? Math.round(n * 100) : 0;
};

const fromCents = (cents: number): string => (cents / 100).toFixed(2);

/** Jumlah beberapa nominal desimal dalam sen (hindari galat floating point). */
export const sumMoney = (
    values: ReadonlyArray<string | number | null | undefined>,
): string => fromCents(values.reduce<number>((sum, v) => sum + toCents(v), 0));

/** Sisa uang muka = nominal - terselesaikan - dikembalikan. */
export const advanceRemaining = (advance: {
    amount: string;
    settled_amount: string;
    returned_amount: string;
}): string =>
    fromCents(
        toCents(advance.amount) -
            toCents(advance.settled_amount) -
            toCents(advance.returned_amount),
    );

/** Kurs awal dialog penyelesaian: IDR selalu 1, mata uang asing memakai kurs dokumen. */
export const settlementRateDefault = (
    currency: string,
    documentRate: string,
): string => (currency === 'IDR' ? '1' : documentRate);

/**
 * Kurs kosong untuk IDR atau input kosong tidak dikirim (backend meresolusi kurs efektif).
 * Mode edit (`clearWhenEmpty`) mengirim `null` eksplisit agar kurs tersimpan lama tidak dipakai ulang.
 */
export const optionalRate = (
    currency: string,
    rate: string,
    clearWhenEmpty = false,
): { exchange_rate?: string | null } => {
    if (currency !== 'IDR' && rate.trim() !== '') {
        return { exchange_rate: rate.trim() };
    }

    return clearWhenEmpty ? { exchange_rate: null } : {};
};

/** Nominal dokumen Treasury selalu dua desimal (sen tidak boleh dibulatkan ke rupiah penuh). */
export const formatTreasuryAmount = (
    value: string | number,
    currency: string,
): string =>
    formatCurrencyByRegionalSettings(value, {
        currency,
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });
