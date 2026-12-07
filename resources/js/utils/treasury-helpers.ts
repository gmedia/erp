import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import { format } from 'date-fns';

/** Tanggal hari ini (yyyy-MM-dd) untuk nilai awal formulir. */
export const todayIso = (): string => format(new Date(), 'yyyy-MM-dd');

const toCents = (value: string | number | null | undefined): number =>
    Math.round(Number(value ?? 0) * 100);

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

/** Kurs kosong untuk IDR atau input kosong tidak dikirim (backend meresolusi kurs efektif). */
export const optionalRate = (
    currency: string,
    rate: string,
): { exchange_rate?: string } =>
    currency !== 'IDR' && rate.trim() !== ''
        ? { exchange_rate: rate.trim() }
        : {};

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
