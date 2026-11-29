import type { ViewModalItemsTableColumn } from '@/components/common/ViewModalItemsTable';
import { FORMAT_LOCALE } from '@/utils/formatters';
import {
    formatCurrencyByRegionalSettings,
    formatNumberByRegionalSettings,
} from '@/utils/number-format';

export type FormatValueInput = string | number | null | undefined;

interface PricingItem {
    quantity: string;
    unit_price: string;
    discount_percent: string;
    tax_percent: string;
    line_total: string;
}

export type LabelTranslator = (key: string, fallback: string) => string;

export function createPricingColumns<T extends PricingItem>(
    formatAmount: (value: FormatValueInput) => string,
    translate?: LabelTranslator,
): ViewModalItemsTableColumn<T>[] {
    const tr = translate ?? ((_key: string, fallback: string) => fallback);

    return [
        {
            key: 'quantity',
            header: tr('column.qty', 'Qty'),
            align: 'right',
            render: (item) => formatQuantity(item.quantity),
        },
        {
            key: 'unit_price',
            header: tr('column.unit_price', 'Unit Price'),
            align: 'right',
            render: (item) => formatAmount(item.unit_price),
        },
        {
            key: 'discount_percent',
            header: tr('column.discount_percent', 'Disc %'),
            align: 'right',
            render: (item) => formatPercent(item.discount_percent),
        },
        {
            key: 'tax_percent',
            header: tr('column.tax_percent', 'Tax %'),
            align: 'right',
            render: (item) => formatPercent(item.tax_percent),
        },
        {
            key: 'line_total',
            header: tr('column.line_total', 'Line Total'),
            align: 'right',
            render: (item) => formatAmount(item.line_total),
        },
    ];
}

export function createAmountFormatter(currency?: string) {
    return (value: FormatValueInput) =>
        formatCurrencyByRegionalSettings(value ?? 0, {
            locale: FORMAT_LOCALE,
            currency: currency || undefined,
            minimumFractionDigits: 0,
            maximumFractionDigits: 2,
        });
}

export function formatQuantity(value: FormatValueInput) {
    return formatNumberByRegionalSettings(value ?? 0, {
        locale: FORMAT_LOCALE,
        minimumFractionDigits: 0,
        maximumFractionDigits: 2,
    });
}

export function formatPercent(value: FormatValueInput) {
    return `${formatNumberByRegionalSettings(value ?? 0, {
        locale: FORMAT_LOCALE,
        minimumFractionDigits: 0,
        maximumFractionDigits: 2,
    })}%`;
}
