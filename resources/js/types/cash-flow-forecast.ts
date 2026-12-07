export type ForecastScenario = 'base' | 'optimistic' | 'pessimistic';
export type ForecastGranularity = 'weekly' | 'monthly';
export type ForecastHorizon = 30 | 60 | 90 | 180;
export type ForecastDirection = 'inflow' | 'outflow';

export interface ForecastBucket {
    period_start: string;
    period_end: string;
    label: string;
    inflows: string;
    outflows: string;
    net_cash_flow: string;
    opening_balance: string;
    closing_balance: string;
    by_source: Record<string, string>;
    is_shortfall: boolean;
}

export interface ForecastShortfallAlert {
    period_start: string;
    period_end: string;
    label: string;
    closing_balance: string;
    min_cash_threshold: string;
    shortfall_amount: string;
}

export interface ForecastDrilldownItem {
    source: string;
    direction: ForecastDirection;
    date: string | null;
    amount_idr: string;
    currency: string;
    rate: string;
    rate_source: string;
    reference: string;
    label: string;
    branch_id: number | null;
}

export interface CashFlowForecast {
    as_of_date: string;
    horizon_days: ForecastHorizon;
    granularity: ForecastGranularity;
    scenario: ForecastScenario;
    branch_id: number | null;
    currency: string;
    min_cash_threshold: string;
    opening_cash_balance: string;
    buckets: ForecastBucket[];
    shortfall_alerts: ForecastShortfallAlert[];
    unscheduled_items: ForecastDrilldownItem[];
    drilldown_items: ForecastDrilldownItem[];
}

export interface CashFlowForecastFilters {
    scenario: ForecastScenario;
    horizon: ForecastHorizon;
    granularity: ForecastGranularity;
    /** `all` = seluruh cabang (hanya untuk `view_all_branches`). */
    branch: string;
}

export interface CashFlowForecastAdjustment {
    id: number;
    ulid: string;
    branch_id: number | null;
    branch: { id: number; name: string } | null;
    scenario: ForecastScenario;
    direction: ForecastDirection;
    category: string;
    expected_date: string;
    currency: string;
    amount: string;
    description: string;
    is_active: boolean;
}
