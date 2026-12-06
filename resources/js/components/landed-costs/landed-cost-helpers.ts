import {
    type LandedCost,
    type LandedCostAllocationMethod,
    type LandedCostFormValues,
    type LandedCostLineFormValue,
    type LandedCostPayload,
    type LandedCostType,
} from '@/types/landed-cost';
import { FORMAT_LOCALE } from '@/utils/formatters';
import {
    formatCurrencyByRegionalSettings,
    formatNumberByRegionalSettings,
} from '@/utils/number-format';

export const LANDED_COST_API = '/api/landed-costs';

export const LANDED_COST_QUERY = 'landed-costs';

export const LANDED_COST_QUERY_KEY = [LANDED_COST_QUERY];

export const ALLOCATION_METHOD_OPTIONS: ReadonlyArray<{
    value: LandedCostAllocationMethod;
    key: string;
    fallback: string;
}> = [
    {
        value: 'value',
        key: 'form_fields.landed_costs.method_value',
        fallback: 'By value',
    },
    {
        value: 'quantity',
        key: 'form_fields.landed_costs.method_quantity',
        fallback: 'By quantity',
    },
    {
        value: 'equal',
        key: 'form_fields.landed_costs.method_equal',
        fallback: 'Equal per item',
    },
];

export const COST_TYPE_OPTIONS: ReadonlyArray<{
    value: LandedCostType;
    fallback: string;
}> = [
    { value: 'freight', fallback: 'Freight' },
    { value: 'customs', fallback: 'Customs' },
    { value: 'insurance', fallback: 'Insurance' },
    { value: 'handling', fallback: 'Handling' },
    { value: 'other', fallback: 'Other' },
];

export const LANDED_COST_STATUS_OPTIONS = [
    'draft',
    'posted',
    'cancelled',
] as const;

export const DEFAULT_CURRENCY = 'IDR';

export const EMPTY_LINE: LandedCostLineFormValue = {
    cost_type: '',
    description: '',
    supplier_id: '',
    supplier_label: '',
    supplier_bill_id: '',
    supplier_bill_label: '',
    credit_account_id: '',
    credit_account_label: '',
    amount: '',
};

export const createEmptyLandedCostForm = (
    branchId = '',
): LandedCostFormValues => ({
    branch_id: branchId,
    goods_receipt_id: '',
    cost_date: new Date().toISOString().slice(0, 10),
    allocation_method: 'value',
    currency: DEFAULT_CURRENCY,
    exchange_rate: '1',
    notes: '',
    lines: [{ ...EMPTY_LINE }],
});

export const toLandedCostFormValues = (
    item: LandedCost,
): LandedCostFormValues => ({
    branch_id: String(item.branch_id),
    goods_receipt_id: String(item.goods_receipt_id),
    cost_date: item.cost_date,
    allocation_method: item.allocation_method,
    currency: item.currency,
    exchange_rate: item.exchange_rate,
    notes: item.notes ?? '',
    lines: (item.lines ?? []).map((line) => ({
        cost_type: line.cost_type,
        description: line.description,
        supplier_id: line.supplier_id ? String(line.supplier_id) : '',
        supplier_label: '',
        supplier_bill_id: line.supplier_bill_id
            ? String(line.supplier_bill_id)
            : '',
        supplier_bill_label: '',
        credit_account_id: String(line.credit_account_id),
        credit_account_label: '',
        amount: line.amount,
    })),
});

const toNumber = (value: string): number => {
    const parsed = Number(value);
    return Number.isFinite(parsed) ? parsed : 0;
};

export const sumLandedCostLines = (lines: LandedCostLineFormValue[]): number =>
    Math.round(
        lines.reduce((sum, line) => sum + toNumber(line.amount), 0) * 100,
    ) / 100;

export const computeBaseTotal = (
    total: number,
    currency: string,
    exchangeRate: string,
): number => {
    const rate = currency === DEFAULT_CURRENCY ? 1 : toNumber(exchangeRate);
    return Math.round(total * rate * 100) / 100;
};

export const isForeignCurrency = (currency: string): boolean =>
    currency !== '' && currency.toUpperCase() !== DEFAULT_CURRENCY;

export const buildLandedCostPayload = (
    values: LandedCostFormValues,
    mode: 'create' | 'update',
): Partial<LandedCostPayload> => {
    const currency = (values.currency || DEFAULT_CURRENCY).toUpperCase();
    const exchangeRate = isForeignCurrency(currency)
        ? values.exchange_rate.trim() || null
        : '1';

    const base = {
        cost_date: values.cost_date,
        allocation_method:
            values.allocation_method as LandedCostAllocationMethod,
        currency,
        exchange_rate: exchangeRate,
        notes: values.notes.trim() || null,
        lines: values.lines.map((line) => ({
            cost_type: line.cost_type as LandedCostType,
            description: line.description.trim(),
            supplier_id: line.supplier_id ? Number(line.supplier_id) : null,
            supplier_bill_id: line.supplier_bill_id
                ? Number(line.supplier_bill_id)
                : null,
            credit_account_id: Number(line.credit_account_id),
            amount: Number(line.amount || 0).toFixed(2),
        })),
    };

    if (mode === 'update') {
        return base;
    }

    return {
        ...base,
        branch_id: Number(values.branch_id),
        goods_receipt_id: Number(values.goods_receipt_id),
    };
};

export const formatLandedCostAmount = (
    value: string | number | null | undefined,
    currency = DEFAULT_CURRENCY,
): string =>
    formatCurrencyByRegionalSettings(toNumber(String(value ?? 0)), {
        locale: FORMAT_LOCALE,
        currency,
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });

export const formatLandedCostQuantity = (
    value: string | number | null | undefined,
): string =>
    formatNumberByRegionalSettings(toNumber(String(value ?? 0)), {
        locale: FORMAT_LOCALE,
        minimumFractionDigits: 0,
        maximumFractionDigits: 4,
    });
