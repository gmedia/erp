'use client';

import { formatCurrencyByRegionalSettings } from '@/utils/number-format';

/** Nominal rupiah mengikuti pengaturan regional; nilai kosong tampil sebagai "-". */
export function formatIdr(value: string | number | null | undefined): string {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    return formatCurrencyByRegionalSettings(value, { currency: 'IDR' });
}

/** Satu baris label-nominal untuk ringkasan total dan slip gaji. */
export function MoneyRow({
    label,
    value,
    strong = false,
}: Readonly<{
    label: string;
    value: string | number | null | undefined;
    strong?: boolean;
}>) {
    return (
        <div
            className={
                strong
                    ? 'flex items-baseline justify-between gap-3 border-t border-border pt-2 font-semibold'
                    : 'flex items-baseline justify-between gap-3 py-1 text-sm'
            }
        >
            <span className={strong ? '' : 'text-muted-foreground'}>
                {label}
            </span>
            <span className="tabular-nums">{formatIdr(value)}</span>
        </div>
    );
}
