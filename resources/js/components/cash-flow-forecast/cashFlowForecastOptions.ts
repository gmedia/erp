import { type Option } from '@/components/common/SelectField';
import { type TranslatableLabel } from '@/components/common/TranslatedText';
import {
    type ForecastDirection,
    type ForecastGranularity,
    type ForecastHorizon,
    type ForecastScenario,
} from '@/types/cash-flow-forecast';

export const FORECAST_SCENARIOS: readonly ForecastScenario[] = [
    'base',
    'optimistic',
    'pessimistic',
];

export const FORECAST_HORIZONS: readonly ForecastHorizon[] = [30, 60, 90, 180];

export const FORECAST_GRANULARITIES: readonly ForecastGranularity[] = [
    'weekly',
    'monthly',
];

export const ADJUSTMENT_CATEGORIES = [
    'capex',
    'tax_installment',
    'loan_repayment',
    'dividend',
    'financing',
    'other',
] as const;

export const FORECAST_DIRECTIONS: readonly ForecastDirection[] = [
    'inflow',
    'outflow',
];

const PREFIX = 'cash_flow_forecast';

const FALLBACKS: Record<string, string> = {
    'scenario.base': 'Base',
    'scenario.optimistic': 'Optimistic',
    'scenario.pessimistic': 'Pessimistic',
    'granularity.weekly': 'Weekly',
    'granularity.monthly': 'Monthly',
    'direction.inflow': 'Cash in',
    'direction.outflow': 'Cash out',
    'category.capex': 'Capital expenditure',
    'category.tax_installment': 'Tax installment',
    'category.loan_repayment': 'Loan repayment',
    'category.dividend': 'Dividend',
    'category.financing': 'Financing',
    'category.other': 'Other',
    'source.customer_invoice': 'Customer receivables',
    'source.sales_order_unbilled': 'Unbilled sales orders',
    'source.sales_order_milestone': 'Sales milestones',
    'source.recurring_journal': 'Recurring journals',
    'source.adjustment': 'Manual adjustments',
    'source.supplier_bill': 'Supplier payables',
    'source.purchase_order_unbilled': 'Unbilled purchase orders',
    'source.payable_hook': 'Other obligations',
};

/** Label terjemahan untuk nilai enum (`group.value`), mis. `scenario.base`. */
export function forecastLabel(group: string, value: string): TranslatableLabel {
    return {
        key: `${PREFIX}.${group}.${value}`,
        fallback: FALLBACKS[`${group}.${value}`] ?? value,
    };
}

export function forecastOptions(
    group: string,
    values: readonly string[],
): Option[] {
    return values.map((value) => ({
        value,
        label: forecastLabel(group, value),
    }));
}
