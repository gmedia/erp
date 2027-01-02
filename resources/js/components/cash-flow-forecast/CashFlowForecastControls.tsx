'use client';

import { AsyncSelect } from '@/components/common/AsyncSelect';
import {
    LabelText,
    useTranslatableText,
} from '@/components/common/TranslatedText';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { useTranslation } from '@/contexts/i18n-context';
import {
    type CashFlowForecastFilters,
    type ForecastGranularity,
    type ForecastHorizon,
    type ForecastScenario,
} from '@/types/cash-flow-forecast';
import { Download } from 'lucide-react';
import {
    FORECAST_GRANULARITIES,
    FORECAST_HORIZONS,
    FORECAST_SCENARIOS,
    forecastLabel,
} from './cashFlowForecastOptions';

export const ALL_BRANCHES = 'all';

function ControlLabel({
    k,
    fallback,
}: Readonly<{ k: string; fallback: string }>) {
    return (
        <span className="text-sm font-medium">
            <LabelText label={{ key: k, fallback }} />
        </span>
    );
}

function SegmentedControl<T extends string>({
    ariaLabel,
    group,
    values,
    value,
    onChange,
}: Readonly<{
    ariaLabel: string;
    group: string;
    values: readonly T[];
    value: T;
    onChange: (next: T) => void;
}>) {
    return (
        <ToggleGroup
            type="single"
            variant="outline"
            aria-label={ariaLabel}
            value={value}
            // Radix mengirim string kosong saat item aktif diklik lagi; pilihan wajib tetap satu.
            onValueChange={(next) => next && onChange(next as T)}
            className="w-fit flex-wrap"
        >
            {values.map((item) => (
                <ToggleGroupItem
                    key={item}
                    value={item}
                    className="px-3 data-[state=on]:bg-primary data-[state=on]:text-primary-foreground"
                >
                    <LabelText label={forecastLabel(group, item)} />
                </ToggleGroupItem>
            ))}
        </ToggleGroup>
    );
}

interface CashFlowForecastControlsProps {
    filters: CashFlowForecastFilters;
    onChange: (patch: Partial<CashFlowForecastFilters>) => void;
    canPickBranch: boolean;
    canExport: boolean;
    exporting: boolean;
    onExport: (format: 'xlsx' | 'csv') => void;
}

export function CashFlowForecastControls({
    filters,
    onChange,
    canPickBranch,
    canExport,
    exporting,
    onExport,
}: Readonly<CashFlowForecastControlsProps>) {
    const { t } = useTranslation();
    const branchPlaceholder = useTranslatableText({
        key: 'filter.select_branch',
        fallback: 'Select branch',
    });
    const allBranches = useTranslatableText({
        key: 'filter.all_branches',
        fallback: 'All branches',
    });

    return (
        <Card>
            <CardContent className="flex flex-col gap-4 pt-4">
                <div className="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-4">
                    <div className="flex flex-col gap-1.5">
                        <ControlLabel
                            k="cash_flow_forecast.form.scenario"
                            fallback="Scenario"
                        />
                        <SegmentedControl<ForecastScenario>
                            ariaLabel={t('cash_flow_forecast.form.scenario')}
                            group="scenario"
                            values={FORECAST_SCENARIOS}
                            value={filters.scenario}
                            onChange={(scenario) => onChange({ scenario })}
                        />
                    </div>
                    <div className="flex flex-col gap-1.5">
                        <ControlLabel
                            k="cash_flow_forecast.horizon"
                            fallback="Horizon"
                        />
                        <Select
                            value={String(filters.horizon)}
                            onValueChange={(value) =>
                                onChange({
                                    horizon: Number(value) as ForecastHorizon,
                                })
                            }
                        >
                            <SelectTrigger
                                className="w-full"
                                aria-label={t('cash_flow_forecast.horizon')}
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {FORECAST_HORIZONS.map((days) => (
                                    <SelectItem key={days} value={String(days)}>
                                        {t('cash_flow_forecast.horizon_days', {
                                            days: String(days),
                                        })}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>
                    <div className="flex flex-col gap-1.5">
                        <ControlLabel
                            k="cash_flow_forecast.granularity"
                            fallback="Frequency"
                        />
                        <SegmentedControl<ForecastGranularity>
                            ariaLabel={t('cash_flow_forecast.granularity')}
                            group="granularity"
                            values={FORECAST_GRANULARITIES}
                            value={filters.granularity}
                            onChange={(granularity) =>
                                onChange({ granularity })
                            }
                        />
                    </div>
                    {canPickBranch ? (
                        <div className="flex flex-col gap-1.5">
                            <ControlLabel k="column.branch" fallback="Branch" />
                            <AsyncSelect
                                url="/api/branches"
                                label={t('column.branch')}
                                value={filters.branch}
                                onValueChange={(branch) => onChange({ branch })}
                                placeholder={branchPlaceholder}
                                leadingOption={{
                                    value: ALL_BRANCHES,
                                    label: allBranches,
                                }}
                            />
                        </div>
                    ) : null}
                </div>
                {canExport ? (
                    <div className="flex flex-wrap gap-2">
                        <Button
                            type="button"
                            variant="secondary"
                            size="sm"
                            disabled={exporting}
                            onClick={() => onExport('xlsx')}
                        >
                            <Download className="h-4 w-4" />
                            {t('cash_flow_forecast.export_xlsx')}
                        </Button>
                        <Button
                            type="button"
                            variant="secondary"
                            size="sm"
                            disabled={exporting}
                            onClick={() => onExport('csv')}
                        >
                            <Download className="h-4 w-4" />
                            {t('cash_flow_forecast.export_csv')}
                        </Button>
                    </div>
                ) : null}
            </CardContent>
        </Card>
    );
}
