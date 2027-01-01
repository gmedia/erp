export type PivotDatasetKey =
    'sales_invoices' | 'purchase_bills' | 'journal_lines';

export type PivotDimensionKey =
    'month' | 'branch' | 'status' | 'customer' | 'supplier' | 'account_type';

export type PivotMetricKey = 'sum' | 'count';

export type PivotChartType = 'bar' | 'stacked_bar' | 'line';

export type PivotWidgetSize = 'sm' | 'md' | 'lg';

export interface PivotAxisEntry {
    key: string;
    label: string;
}

export interface PivotResult {
    dataset: string;
    row_dim: string;
    col_dim: string;
    metric: string;
    date_from: string;
    date_to: string;
    rows: PivotAxisEntry[];
    columns: PivotAxisEntry[];
    matrix: Record<string, Record<string, string>>;
    row_totals: Record<string, string>;
    col_totals: Record<string, string>;
    grand_total: string;
    truncated: boolean;
}

export interface DashboardLayoutWidget {
    widget_key: string;
    visible: boolean;
    size: PivotWidgetSize;
    position: number;
}

export interface DashboardWidgetCatalogEntry {
    widget_key: string;
    label: string;
    default_size: PivotWidgetSize;
}

export interface DashboardLayoutResponse {
    widgets: DashboardLayoutWidget[];
    catalog: DashboardWidgetCatalogEntry[];
    customized: boolean;
}
