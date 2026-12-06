import {
    createSelectFilterField,
    type FieldDescriptor,
    type SelectOption,
} from '@/components/common/filters';

export const TAX_PERIOD_MONTHS = Array.from(
    { length: 12 },
    (_, index) => index + 1,
);

export function currentTaxPeriod(now: Date = new Date()): {
    year: number;
    month: number;
} {
    return { year: now.getFullYear(), month: now.getMonth() + 1 };
}

export function taxPeriodYears(centerYear: number, span = 5): number[] {
    return Array.from(
        { length: span * 2 + 1 },
        (_, index) => centerYear - span + index,
    );
}

const TAX_PERIOD_MONTH_FALLBACKS = [
    'January',
    'February',
    'March',
    'April',
    'May',
    'June',
    'July',
    'August',
    'September',
    'October',
    'November',
    'December',
];

export function taxPeriodMonthOptions(): SelectOption[] {
    return TAX_PERIOD_MONTHS.map((month) => ({
        value: String(month),
        label: {
            key: `tax_period.month_${month}`,
            fallback: TAX_PERIOD_MONTH_FALLBACKS[month - 1] ?? String(month),
        },
    }));
}

export function taxPeriodYearOptions(centerYear: number): SelectOption[] {
    return taxPeriodYears(centerYear).map((year) => ({
        value: String(year),
        label: String(year),
    }));
}

export function taxPeriodFilterFields(
    centerYear: number = currentTaxPeriod().year,
): FieldDescriptor[] {
    return [
        createSelectFilterField(
            'tax_period_year',
            { key: 'column.tax_period_year', fallback: 'Tax year' },
            taxPeriodYearOptions(centerYear),
            { key: 'filter.select_tax_period_year', fallback: 'Select year' },
        ),
        createSelectFilterField(
            'tax_period_month',
            { key: 'column.tax_period_month', fallback: 'Tax month' },
            taxPeriodMonthOptions(),
            { key: 'filter.select_tax_period_month', fallback: 'Select month' },
        ),
    ];
}

export function withoutEmptyTaxPeriod<
    T extends {
        tax_period_year?: string | number;
        tax_period_month?: string | number;
    },
>(filters: T): T {
    const next = { ...filters };

    if (next.tax_period_year === '') next.tax_period_year = undefined;
    if (next.tax_period_month === '') next.tax_period_month = undefined;

    return next;
}

export function taxPeriodQueryParams(filters: {
    tax_period_year?: string;
    tax_period_month?: string;
}): Record<string, string> {
    const params: Record<string, string> = {};

    if (filters.tax_period_year) {
        params.tax_period_year = filters.tax_period_year;
    }

    if (filters.tax_period_month) {
        params.tax_period_month = filters.tax_period_month;
    }

    return params;
}
