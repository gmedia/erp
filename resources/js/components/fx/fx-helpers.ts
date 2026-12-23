import { formatNumber } from '@/utils/formatters';

export const BASE_CURRENCY_CODE = 'IDR';

/** Jenis kurs (selaras `ExchangeRate::RATE_TYPES`). */
export const RATE_TYPE_COMMERCIAL = 'commercial_psak10';
export const RATE_TYPE_TAX = 'tax_kmk';

export const RATE_TYPE_OPTIONS = [
    {
        value: RATE_TYPE_COMMERCIAL,
        label: {
            key: 'fx.rate_type.commercial_psak10',
            fallback: 'Commercial (PSAK 221)',
        },
    },
    {
        value: RATE_TYPE_TAX,
        label: { key: 'fx.rate_type.tax_kmk', fallback: 'Tax (KMK)' },
    },
] as const;

export const FX_REVALUATION_STATUSES = ['draft', 'posted', 'reversed'] as const;
export type FxRevaluationStatus = (typeof FX_REVALUATION_STATUSES)[number];

export const FX_REVALUATION_STATUS_OPTIONS = FX_REVALUATION_STATUSES.map(
    (value) => ({
        value,
        label: { key: `fx.revaluation_status.${value}`, fallback: value },
    }),
);

/** Kurs ditampilkan hingga 6 desimal sesuai kolom `rate` (decimal 6). */
export function formatRate(value: string | number | null | undefined): string {
    return formatNumber(value, {
        minimumFractionDigits: 0,
        maximumFractionDigits: 6,
    });
}

/** Nominal IDR tanpa simbol, dua desimal. */
export function formatIdr(value: string | number | null | undefined): string {
    return formatNumber(value, {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });
}

/** Cabang `null` berarti kurs/revaluasi global (lintas cabang). */
export function branchLabel(
    branch: { name: string } | null | undefined,
    globalFallback: string,
): string {
    return branch?.name ?? globalFallback;
}

export function toTrimmedUpper(value: string): string {
    return value.trim().toUpperCase();
}
