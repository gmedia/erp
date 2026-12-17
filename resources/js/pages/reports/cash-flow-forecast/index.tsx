'use client';

import { CashFlowForecastAdjustmentsTab } from '@/components/cash-flow-forecast/CashFlowForecastAdjustmentsTab';
import { CashFlowForecastBucketTable } from '@/components/cash-flow-forecast/CashFlowForecastBucketTable';
import { CashFlowForecastChart } from '@/components/cash-flow-forecast/CashFlowForecastChart';
import {
    ALL_BRANCHES,
    CashFlowForecastControls,
} from '@/components/cash-flow-forecast/CashFlowForecastControls';
import { CashFlowForecastDrilldownDrawer } from '@/components/cash-flow-forecast/CashFlowForecastDrilldownDrawer';
import {
    FORECAST_GRANULARITIES,
    FORECAST_HORIZONS,
    FORECAST_SCENARIOS,
} from '@/components/cash-flow-forecast/cashFlowForecastOptions';
import { CashFlowForecastSummary } from '@/components/cash-flow-forecast/CashFlowForecastSummary';
import { PageHeader } from '@/components/common/PageHeader';
import { TranslatedText } from '@/components/common/TranslatedText';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/i18n-context';
import { useExport } from '@/hooks/useExport';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import {
    type CashFlowForecast,
    type CashFlowForecastFilters,
    type ForecastBucket,
    type ForecastGranularity,
    type ForecastHorizon,
    type ForecastScenario,
} from '@/types/cash-flow-forecast';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { useSearchParams } from 'react-router-dom';

const ENDPOINT = '/api/reports/cash-flow-forecast';
const QUERY_KEY = 'cash-flow-forecast';

const DEFAULT_FILTERS: CashFlowForecastFilters = {
    scenario: 'base',
    horizon: 90,
    granularity: 'weekly',
    branch: ALL_BRANCHES,
};

function pickOption<T extends string | number>(
    raw: string | null,
    allowed: readonly T[],
    fallback: T,
): T {
    return allowed.find((option) => String(option) === raw) ?? fallback;
}

/** Tautan langsung (mis. dari Asisten AI) -> filter awal; param tidak valid jatuh ke default. */
function filtersFromSearchParams(
    searchParams: URLSearchParams,
): CashFlowForecastFilters {
    return {
        ...DEFAULT_FILTERS,
        scenario: pickOption<ForecastScenario>(
            searchParams.get('scenario'),
            FORECAST_SCENARIOS,
            DEFAULT_FILTERS.scenario,
        ),
        horizon: pickOption<ForecastHorizon>(
            searchParams.get('horizon_days'),
            FORECAST_HORIZONS,
            DEFAULT_FILTERS.horizon,
        ),
        granularity: pickOption<ForecastGranularity>(
            searchParams.get('granularity'),
            FORECAST_GRANULARITIES,
            DEFAULT_FILTERS.granularity,
        ),
    };
}

function toParams(filters: CashFlowForecastFilters): Record<string, string> {
    return {
        scenario: filters.scenario,
        horizon_days: String(filters.horizon),
        granularity: filters.granularity,
        ...(filters.branch === ALL_BRANCHES
            ? {}
            : { branch_id: filters.branch }),
    };
}

export default function CashFlowForecastPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();
    const [searchParams] = useSearchParams();
    const [filters, setFilters] = useState<CashFlowForecastFilters>(() =>
        filtersFromSearchParams(searchParams),
    );
    const [selected, setSelected] = useState<ForecastBucket | null>(null);
    const { exporting, exportData } = useExport({
        endpoint: `${ENDPOINT}/export`,
    });

    const pageTitle = t('page.cash_flow_forecast.title');
    const params = toParams(filters);

    const { data, isLoading, isError } = useQuery({
        queryKey: [QUERY_KEY, params],
        queryFn: async () => {
            const response = await axios.get<{ data: CashFlowForecast }>(
                ENDPOINT,
                {
                    params,
                },
            );

            return response.data.data;
        },
    });

    const refresh = () =>
        void queryClient.invalidateQueries({ queryKey: [QUERY_KEY] });

    return (
        <>
            <Helmet>
                <title>{pageTitle}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    { title: t('menu.dashboard'), href: '/dashboard' },
                    { title: pageTitle, href: '/reports/cash-flow-forecast' },
                ]}
            >
                <div className="flex w-full flex-col gap-4 p-4 max-md:gap-2 max-md:px-2">
                    <PageHeader
                        title={pageTitle}
                        description={t('page.cash_flow_forecast.description')}
                    />
                    <Tabs defaultValue="forecast" className="gap-3">
                        <TabsList>
                            <TabsTrigger value="forecast">
                                {t('page.cash_flow_forecast.tab_forecast')}
                            </TabsTrigger>
                            <TabsTrigger value="adjustments">
                                {t('page.cash_flow_forecast.tab_adjustments')}
                            </TabsTrigger>
                        </TabsList>
                        <TabsContent
                            value="forecast"
                            className="flex flex-col gap-4"
                        >
                            <CashFlowForecastControls
                                filters={filters}
                                onChange={(patch) =>
                                    setFilters((current) => ({
                                        ...current,
                                        ...patch,
                                    }))
                                }
                                canPickBranch={can('view_all_branches')}
                                canExport={can(
                                    'cash_flow_forecast_report.export',
                                )}
                                exporting={exporting}
                                onExport={(format) =>
                                    void exportData({ ...params, format })
                                }
                            />
                            {isLoading ? (
                                <p className="text-sm text-muted-foreground">
                                    <TranslatedText
                                        k="common.loading"
                                        fallback="Loading..."
                                    />
                                </p>
                            ) : null}
                            {isError ? (
                                <p
                                    role="alert"
                                    className="text-sm text-destructive-foreground"
                                >
                                    <TranslatedText
                                        k="cash_flow_forecast.load_failed"
                                        fallback="Failed to load the forecast."
                                    />
                                </p>
                            ) : null}
                            {data ? (
                                <>
                                    <CashFlowForecastSummary forecast={data} />
                                    <CashFlowForecastChart
                                        buckets={data.buckets}
                                    />
                                    <CashFlowForecastBucketTable
                                        buckets={data.buckets}
                                        onSelect={setSelected}
                                    />
                                    <CashFlowForecastDrilldownDrawer
                                        bucket={selected}
                                        items={data.drilldown_items}
                                        onClose={() => setSelected(null)}
                                    />
                                </>
                            ) : null}
                        </TabsContent>
                        <TabsContent value="adjustments">
                            <CashFlowForecastAdjustmentsTab
                                defaultScenario={filters.scenario}
                                onChanged={refresh}
                            />
                        </TabsContent>
                    </Tabs>
                </div>
            </AppLayout>
        </>
    );
}
