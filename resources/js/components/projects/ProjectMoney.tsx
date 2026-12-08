'use client';

import { FORMAT_LOCALE } from '@/utils/formatters';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';

/** Nominal proyek (string desimal dari API) dengan format regional; mata uang opsional. */
export function formatProjectAmount(
    value: string | number | null | undefined,
    currency?: string | null,
): string {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    return formatCurrencyByRegionalSettings(value, {
        locale: FORMAT_LOCALE,
        currency: currency || undefined,
        minimumFractionDigits: 0,
        maximumFractionDigits: 2,
    });
}

export function ProjectMoney({
    value,
    currency,
}: Readonly<{
    value: string | number | null | undefined;
    currency?: string | null;
}>) {
    return (
        <span className="whitespace-nowrap tabular-nums">
            {formatProjectAmount(value, currency)}
        </span>
    );
}
