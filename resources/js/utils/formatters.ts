import { getStoredLocale } from '../lib/locale-storage';
import {
    formatDateByRegionalSettings,
    formatDateTimeByRegionalSettings,
    formatTimeByRegionalSettings,
    type RegionalDateFormatOptions,
} from './date-format';
import {
    formatCurrencyByRegionalSettings,
    formatNumberByRegionalSettings,
} from './number-format';

export type FormatInput = string | number | null | undefined;

const EMPTY_VALUE = '-';

// Sengaja bukan locale UI: angka/uang mengikuti Setting perusahaan (keputusan pemilik #527).
export const FORMAT_LOCALE = 'id-ID';

/** Angka dengan pemisah dari Setting perusahaan. Kosong/tidak valid → `-`. */
export function formatNumber(
    value: FormatInput,
    options: {
        minimumFractionDigits?: number;
        maximumFractionDigits?: number;
    } = {},
): string {
    if (value === null || value === undefined || value === '') {
        return EMPTY_VALUE;
    }

    return formatNumberByRegionalSettings(value, {
        locale: FORMAT_LOCALE,
        ...options,
    });
}

/**
 * Uang dengan simbol dari Setting `currency`. Bila Setting kosong, angka tampil
 * tanpa simbol (tidak ada fallback mata uang di frontend).
 */
export function formatCurrency(
    value: FormatInput,
    options: { currency?: string; maximumFractionDigits?: number } = {},
): string {
    if (value === null || value === undefined || value === '') {
        return EMPTY_VALUE;
    }

    const { maximumFractionDigits = 2, currency } = options;

    return formatCurrencyByRegionalSettings(value, {
        locale: FORMAT_LOCALE,
        currency,
        minimumFractionDigits: 0,
        maximumFractionDigits,
    });
}

/** Persen dengan pemisah dari Setting perusahaan, mis. `27,3%`. */
export function formatPercent(
    value: FormatInput,
    options: {
        minimumFractionDigits?: number;
        maximumFractionDigits?: number;
    } = {},
): string {
    if (value === null || value === undefined || value === '') {
        return EMPTY_VALUE;
    }

    const {
        minimumFractionDigits = 1,
        maximumFractionDigits = minimumFractionDigits,
    } = options;
    const formatted = formatNumber(value, {
        minimumFractionDigits,
        maximumFractionDigits,
    });

    return formatted === EMPTY_VALUE ? EMPTY_VALUE : `${formatted}%`;
}

/**
 * Angka ringkas grafik. Satuan mengikuti locale UI (`rb`/`jt` untuk id,
 * `K`/`M` untuk en); pemisah desimal tetap dari Setting perusahaan.
 */
export function formatCompactNumber(value: FormatInput): string {
    if (value === null || value === undefined || value === '') {
        return EMPTY_VALUE;
    }

    const numeric =
        typeof value === 'number' ? value : Number.parseFloat(value);
    if (!Number.isFinite(numeric)) {
        return EMPTY_VALUE;
    }
    if (numeric === 0) {
        return '0';
    }

    const isIndonesian = getStoredLocale() === 'id';
    const sign = numeric < 0 ? '-' : '';
    const absolute = Math.abs(numeric);

    if (absolute < 1000) {
        const plain = isIndonesian
            ? formatNumber(absolute, { maximumFractionDigits: 1 })
            : absolute.toString();

        return `${sign}${plain}`;
    }

    const units = isIndonesian
        ? [
              { threshold: 1_000_000_000, divisor: 1_000_000_000, suffix: 'M' },
              { threshold: 1_000_000, divisor: 1_000_000, suffix: 'jt' },
              { threshold: 1_000, divisor: 1_000, suffix: 'rb' },
          ]
        : [
              { threshold: 1_000_000_000, divisor: 1_000_000_000, suffix: 'B' },
              { threshold: 1_000_000, divisor: 1_000_000, suffix: 'M' },
              { threshold: 1_000, divisor: 1_000, suffix: 'K' },
          ];
    const unit = units.find((item) => absolute >= item.threshold) ?? {
        threshold: 1_000,
        divisor: 1_000,
        suffix: isIndonesian ? 'rb' : 'K',
    };
    const scaled = absolute / unit.divisor;
    const formatted = isIndonesian
        ? formatNumber(scaled, {
              minimumFractionDigits: 1,
              maximumFractionDigits: 1,
          })
        : scaled.toFixed(1);

    return `${sign}${formatted}${isIndonesian ? ' ' : ''}${unit.suffix}`;
}

/** Tanggal memakai pola `date_format` dari Setting; nama bulan mengikuti locale UI. */
export function formatDate(
    value: string | Date | number | null | undefined,
    options: Pick<RegionalDateFormatOptions, 'fallback'> = {},
): string {
    return formatDateByRegionalSettings(value, {
        locale: getStoredLocale(),
        ...options,
    });
}

/** Bulan-tahun, mis. `Nov 2026` (en) / `Nov 2026` (id). Pola tetap dari locale. */
export function formatMonth(
    value: string | Date | number | null | undefined,
    options: Pick<RegionalDateFormatOptions, 'fallback'> = {},
): string {
    if (value === null || value === undefined || value === '') {
        return options.fallback ?? EMPTY_VALUE;
    }

    const date = value instanceof Date ? value : new Date(value);
    if (Number.isNaN(date.getTime())) {
        return options.fallback ?? EMPTY_VALUE;
    }

    return new Intl.DateTimeFormat(getStoredLocale(), {
        month: 'short',
        year: 'numeric',
    }).format(date);
}

/** Nama bulan singkat mengikuti locale UI, mis. `Mei` (id) / `May` (en). */
export function formatMonthShort(
    value: string | Date | number | null | undefined,
    options: { fallback?: string } = {},
): string {
    if (value === null || value === undefined || value === '') {
        return options.fallback ?? EMPTY_VALUE;
    }

    const date =
        typeof value === 'number' && value >= 1 && value <= 12
            ? new Date(2000, value - 1, 1)
            : value instanceof Date
              ? value
              : new Date(value);
    if (Number.isNaN(date.getTime())) {
        return options.fallback ?? EMPTY_VALUE;
    }

    return new Intl.DateTimeFormat(getStoredLocale(), {
        month: 'short',
    }).format(date);
}

export function formatDateTime(
    value: string | Date | number | null | undefined,
    options: Pick<RegionalDateFormatOptions, 'fallback'> = {},
): string {
    return formatDateTimeByRegionalSettings(value, {
        locale: getStoredLocale(),
        ...options,
    });
}

export function formatTime(
    value: string | Date | number | null | undefined,
    options: { fallback?: string; withSeconds?: boolean } = {},
): string {
    return formatTimeByRegionalSettings(value, options);
}

/** @deprecated Gunakan `formatCurrency`. Dipertahankan sampai pemanggil dimigrasi. */
export function formatRupiah(value: string | number): string {
    return formatCurrencyByRegionalSettings(value, {
        locale: 'id-ID',
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });
}
