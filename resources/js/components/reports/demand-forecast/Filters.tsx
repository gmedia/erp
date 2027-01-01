import {
    createAsyncSelectFilterField,
    createSelectFilterField,
    createTextFilterField,
    type FieldDescriptor,
    type SelectOption,
} from '@/components/common/filters';

const horizonOptions: SelectOption[] = [
    {
        value: '30',
        label: { key: 'demand_forecast.horizon.30', fallback: '30 days' },
    },
    {
        value: '60',
        label: { key: 'demand_forecast.horizon.60', fallback: '60 days' },
    },
    {
        value: '90',
        label: { key: 'demand_forecast.horizon.90', fallback: '90 days' },
    },
];

const lookbackOptions: SelectOption[] = [
    {
        value: '90',
        label: { key: 'demand_forecast.lookback.90', fallback: '90 days' },
    },
    {
        value: '180',
        label: { key: 'demand_forecast.lookback.180', fallback: '180 days' },
    },
    {
        value: '365',
        label: { key: 'demand_forecast.lookback.365', fallback: '365 days' },
    },
];

const onlyReorderOptions: SelectOption[] = [
    {
        value: '1',
        label: { key: 'demand_forecast.only_reorder.yes', fallback: 'Yes' },
    },
    {
        value: '0',
        label: { key: 'demand_forecast.only_reorder.no', fallback: 'No' },
    },
];

export function createDemandForecastReportFilterFields(): FieldDescriptor[] {
    return [
        createTextFilterField(
            'search',
            { key: 'column.search', fallback: 'Search' },
            {
                key: 'page.demand_forecast.search_placeholder',
                fallback: 'Search product, category, warehouse, branch...',
            },
        ),
        createAsyncSelectFilterField(
            'warehouse_id',
            { key: 'demand_forecast.filter.warehouse', fallback: 'Warehouse' },
            '/api/warehouses',
            {
                key: 'demand_forecast.filter.all_warehouses',
                fallback: 'All warehouses',
            },
        ),
        createAsyncSelectFilterField(
            'branch_id',
            { key: 'demand_forecast.filter.branch', fallback: 'Branch' },
            '/api/branches',
            {
                key: 'demand_forecast.filter.all_branches',
                fallback: 'All branches',
            },
        ),
        createAsyncSelectFilterField(
            'product_category_id',
            { key: 'demand_forecast.filter.category', fallback: 'Category' },
            '/api/product-categories',
            {
                key: 'demand_forecast.filter.all_categories',
                fallback: 'All categories',
            },
        ),
        createSelectFilterField(
            'horizon_days',
            { key: 'demand_forecast.filter.horizon', fallback: 'Horizon' },
            horizonOptions,
            {
                key: 'demand_forecast.filter.select_horizon',
                fallback: 'Select horizon',
            },
        ),
        createSelectFilterField(
            'lookback_days',
            { key: 'demand_forecast.filter.lookback', fallback: 'Lookback' },
            lookbackOptions,
            {
                key: 'demand_forecast.filter.select_lookback',
                fallback: 'Select lookback',
            },
        ),
        createSelectFilterField(
            'only_reorder',
            {
                key: 'demand_forecast.filter.only_reorder',
                fallback: 'Only reorder needed',
            },
            onlyReorderOptions,
            {
                key: 'demand_forecast.filter.all_items',
                fallback: 'All items',
            },
        ),
    ];
}
