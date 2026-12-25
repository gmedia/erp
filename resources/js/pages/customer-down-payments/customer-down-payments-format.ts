import { FORMAT_LOCALE } from '@/utils/formatters';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';

/** Uang dari API tetap string; format memakai helper regional yang sama dengan halaman keuangan lain. */
export function formatDownPaymentMoney(
    value: string | null | undefined,
    currency: string,
): string {
    if (value === null || value === undefined || value === '') {
        return '—';
    }

    return formatCurrencyByRegionalSettings(value, {
        locale: FORMAT_LOCALE,
        currency,
        minimumFractionDigits: 0,
        maximumFractionDigits: 2,
    });
}
