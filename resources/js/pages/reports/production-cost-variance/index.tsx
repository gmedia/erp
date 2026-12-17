'use client';

import { KpiCard } from '@/components/common/KpiCard';
import { PageBanner } from '@/components/common/PageBanner';
import { useListTable } from '@/components/common/list-table';
import { ManufacturingDataTable } from '@/components/manufacturing/ManufacturingDataTable';
import { ManufacturingReportFilterBar } from '@/components/manufacturing/ManufacturingFilterBar';
import { ManufacturingPageShell } from '@/components/manufacturing/ManufacturingPageShell';
import { currentMonthRange } from '@/components/manufacturing/date-range';
import { paginateManufacturingRows } from '@/components/manufacturing/manufacturing-pagination';
import {
    ManufacturingEmptyState,
    ManufacturingErrorAlert,
    ManufacturingStatusBadge,
} from '@/components/manufacturing/manufacturing-ui';
import { Badge } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { cn } from '@/lib/utils';
import type {
    ProductionCostVarianceResult,
    ProductionCostVarianceRow,
} from '@/types/manufacturing-advanced';
import {
    formatCurrency,
    formatDate,
    formatNumber,
    formatPercent,
} from '@/utils/formatters';
import { useQuery } from '@tanstack/react-query';
import type { ColumnDef } from '@tanstack/react-table';
import {
    AlertTriangle,
    BadgeDollarSign,
    ClipboardList,
    Scale,
    TrendingDown,
    TrendingUp,
} from 'lucide-react';
import { useMemo, useState } from 'react';

function money(value: string | number): string {
    return formatCurrency(value);
}

function quantity(value: string | number): string {
    return formatNumber(value, {
        maximumFractionDigits: 4,
    });
}

function varianceTextClass(value: string | number): string {
    const numeric = Number(value);
    if (!Number.isFinite(numeric) || numeric === 0) {
        return 'text-muted-foreground';
    }

    return numeric > 0 ? 'text-destructive-foreground' : 'text-success';
}

function BreakdownRow({
    label,
    value,
    tone,
    emphasize = false,
}: Readonly<{
    label: string;
    value: string;
    tone?: string;
    emphasize?: boolean;
}>) {
    return (
        <div className="flex justify-between gap-2">
            <span
                className={cn(
                    'shrink-0',
                    emphasize
                        ? 'font-medium text-foreground'
                        : 'text-muted-foreground',
                )}
            >
                {label}
            </span>
            <span
                className={cn(
                    'whitespace-nowrap',
                    emphasize && 'font-medium',
                    tone ??
                        (emphasize
                            ? 'text-foreground'
                            : 'text-muted-foreground'),
                )}
            >
                {value}
            </span>
        </div>
    );
}

function CostBreakdown({
    material,
    labor,
    overhead,
    total,
    variance = false,
}: Readonly<{
    material: string;
    labor: string;
    overhead: string;
    total: string;
    variance?: boolean;
}>) {
    const { t } = useTranslation();
    const tone = (value: string) =>
        variance ? varianceTextClass(value) : undefined;

    return (
        <div className="min-w-44 space-y-0.5 text-xs tabular-nums">
            <BreakdownRow
                label={t('page.production_cost_variance.material')}
                value={money(material)}
                tone={tone(material)}
            />
            <BreakdownRow
                label={t('page.production_cost_variance.labor')}
                value={money(labor)}
                tone={tone(labor)}
            />
            <BreakdownRow
                label={t('page.production_cost_variance.overhead')}
                value={money(overhead)}
                tone={tone(overhead)}
            />
            <BreakdownRow
                label={t('page.production_cost_variance.total')}
                value={money(total)}
                tone={tone(total)}
                emphasize
            />
        </div>
    );
}

export default function ProductionCostVarianceReportPage() {
    const { t } = useTranslation();
    const initialRange = useMemo(currentMonthRange, []);
    const table = useListTable(15);

    const [startDate, setStartDate] = useState(initialRange.start);
    const [endDate, setEndDate] = useState(initialRange.end);
    const [branchId, setBranchId] = useState('');

    const query = useQuery({
        queryKey: ['production-cost-variance', startDate, endDate, branchId],
        queryFn: async () => {
            const { data } = await axios.get<{
                data: ProductionCostVarianceResult;
            }>('/api/manufacturing/production-cost-variance', {
                params: {
                    start_date: startDate,
                    end_date: endDate,
                    branch_id: branchId === '' ? undefined : branchId,
                },
            });

            return data.data;
        },
        enabled: startDate !== '' && endDate !== '',
    });

    const { pagedRows, meta } = paginateManufacturingRows(
        query.data?.production_orders ?? [],
        table,
    );

    const summary = query.data?.summary;
    const totalVariance = summary?.total_variance ?? '0';
    const totalVarianceNumeric = Number(totalVariance);
    const varianceTone = varianceTextClass(totalVariance);

    const columns = useMemo<ColumnDef<ProductionCostVarianceRow>[]>(
        () => [
            {
                id: 'order',
                header: t('page.production_cost_variance.order_number'),
                meta: {
                    headerLabel: t(
                        'page.production_cost_variance.order_number',
                    ),
                    identity: true,
                    mobile: 'title',
                    mobileLabel: t(
                        'page.production_cost_variance.order_number',
                    ),
                },
                cell: ({ row }) => (
                    <div className="min-w-0">
                        <div className="font-medium text-foreground">
                            {row.original.order_number}
                        </div>
                        <div className="max-w-44 truncate text-xs text-muted-foreground">
                            {row.original.product_code} —{' '}
                            {row.original.product_name}
                        </div>
                    </div>
                ),
            },
            {
                id: 'status',
                header: t('page.production_cost_variance.status'),
                meta: {
                    headerLabel: t('page.production_cost_variance.status'),
                    mobile: 'badge',
                    mobileLabel: t('page.production_cost_variance.status'),
                },
                cell: ({ row }) => (
                    <ManufacturingStatusBadge status={row.original.status} />
                ),
            },
            {
                id: 'quantities',
                header: t('page.production_cost_variance.quantity'),
                meta: {
                    headerLabel: t('page.production_cost_variance.quantity'),
                    numeric: true,
                    mobile: 'detail',
                    mobileLabel: t('page.production_cost_variance.quantity'),
                },
                cell: ({ row }) => (
                    <div className="text-right text-xs tabular-nums">
                        <div>
                            {t('page.production_cost_variance.planned_qty')}:{' '}
                            {quantity(row.original.planned_qty)}
                        </div>
                        <div className="text-muted-foreground">
                            {t('page.production_cost_variance.actual_qty')}:{' '}
                            {quantity(row.original.actual_qty)}
                        </div>
                    </div>
                ),
            },
            {
                id: 'standard',
                header: t('page.production_cost_variance.standard'),
                meta: {
                    headerLabel: t('page.production_cost_variance.standard'),
                    numeric: true,
                    mobile: 'detail',
                    mobileLabel: t('page.production_cost_variance.standard'),
                },
                cell: ({ row }) => (
                    <CostBreakdown
                        material={row.original.standard_material_cost}
                        labor={row.original.standard_labor_cost}
                        overhead={row.original.standard_overhead_cost}
                        total={row.original.standard_total_cost}
                    />
                ),
            },
            {
                id: 'actual',
                header: t('page.production_cost_variance.actual'),
                meta: {
                    headerLabel: t('page.production_cost_variance.actual'),
                    numeric: true,
                    mobile: 'detail',
                    mobileLabel: t('page.production_cost_variance.actual'),
                },
                cell: ({ row }) => (
                    <CostBreakdown
                        material={row.original.actual_material_cost}
                        labor={row.original.actual_labor_cost}
                        overhead={row.original.actual_overhead_cost}
                        total={row.original.actual_total_cost}
                    />
                ),
            },
            {
                id: 'variance',
                header: t('page.production_cost_variance.variance'),
                meta: {
                    headerLabel: t('page.production_cost_variance.variance'),
                    numeric: true,
                    mobile: 'detail',
                    mobileLabel: t('page.production_cost_variance.variance'),
                },
                cell: ({ row }) => (
                    <div className="space-y-1">
                        <CostBreakdown
                            material={row.original.material_variance}
                            labor={row.original.labor_variance}
                            overhead={row.original.overhead_variance}
                            total={row.original.total_variance}
                            variance
                        />
                        <div className="flex justify-end">
                            {row.original.is_unfavorable ? (
                                <Badge
                                    variant="destructive-soft"
                                    className="hidden md:inline-flex"
                                >
                                    {t(
                                        'page.production_cost_variance.unfavorable',
                                    )}
                                </Badge>
                            ) : (
                                <Badge
                                    variant="success"
                                    className="hidden md:inline-flex"
                                >
                                    {t(
                                        'page.production_cost_variance.favorable',
                                    )}
                                </Badge>
                            )}
                        </div>
                    </div>
                ),
            },
            {
                id: 'flag',
                header: t('page.production_cost_variance.flag'),
                meta: {
                    headerLabel: t('page.production_cost_variance.flag'),
                    mobile: 'badge',
                    mobileLabel: t('page.production_cost_variance.flag'),
                    mobileCardVisible: true,
                },
                cell: ({ row }) =>
                    row.original.is_unfavorable ? (
                        <Badge variant="destructive-soft">
                            {t('page.production_cost_variance.unfavorable')}
                        </Badge>
                    ) : (
                        <Badge variant="success">
                            {t('page.production_cost_variance.favorable')}
                        </Badge>
                    ),
            },
        ],
        [t],
    );

    return (
        <ManufacturingPageShell
            title={t('page.production_cost_variance.title')}
            description={t('page.production_cost_variance.description')}
            meta={
                query.data
                    ? t('page.production_cost_variance.period', {
                          start: formatDate(query.data.period.start_date),
                          end: formatDate(query.data.period.end_date),
                          days: String(query.data.period.days),
                      })
                    : undefined
            }
        >
            <div className="grid grid-cols-2 gap-3 lg:grid-cols-3 xl:grid-cols-5">
                <KpiCard
                    title={t('page.production_cost_variance.summary_orders')}
                    icon={ClipboardList}
                    formattedValue={String(summary?.total_orders ?? 0)}
                    iconColor="text-primary"
                />
                <KpiCard
                    title={t(
                        'page.production_cost_variance.summary_unfavorable',
                    )}
                    icon={AlertTriangle}
                    formattedValue={String(summary?.unfavorable_orders ?? 0)}
                    iconColor="text-warning"
                />
                <KpiCard
                    title={t('page.production_cost_variance.summary_standard')}
                    icon={Scale}
                    formattedValue={money(summary?.total_standard_cost ?? '0')}
                    iconColor="text-info"
                    valueClassName="whitespace-nowrap text-sm sm:text-xl"
                />
                <KpiCard
                    title={t('page.production_cost_variance.summary_actual')}
                    icon={BadgeDollarSign}
                    formattedValue={money(summary?.total_actual_cost ?? '0')}
                    iconColor="text-primary"
                    valueClassName="whitespace-nowrap text-sm sm:text-xl"
                />
                <KpiCard
                    title={t('page.production_cost_variance.summary_variance')}
                    icon={totalVarianceNumeric > 0 ? TrendingUp : TrendingDown}
                    formattedValue={money(totalVariance)}
                    iconColor={varianceTone}
                    valueClassName={cn(
                        'text-sm whitespace-nowrap sm:text-xl',
                        varianceTone,
                    )}
                >
                    <div className="mt-1 flex items-center justify-between gap-2 text-xs text-muted-foreground">
                        <span>
                            {t(
                                'page.production_cost_variance.summary_variance_pct',
                            )}
                        </span>
                        <span className="font-medium whitespace-nowrap tabular-nums">
                            {formatPercent(summary?.variance_pct ?? 0, {
                                minimumFractionDigits: 0,
                                maximumFractionDigits: 2,
                            })}
                        </span>
                    </div>
                </KpiCard>
            </div>

            <ManufacturingReportFilterBar
                startDate={startDate}
                endDate={endDate}
                onStartChange={(value) => {
                    setStartDate(value);
                    table.setPage(1);
                }}
                onEndChange={(value) => {
                    setEndDate(value);
                    table.setPage(1);
                }}
                branchId={branchId}
                onBranchChange={(value) => {
                    setBranchId(value);
                    table.setPage(1);
                }}
            />

            {query.isError ? (
                <ManufacturingErrorAlert
                    error={query.error}
                    onRetry={() => void query.refetch()}
                    title={t('page.production_cost_variance.load_error')}
                />
            ) : null}

            {query.data?.assumptions.actual_labor ? (
                <PageBanner
                    tone="info"
                    title={t('page.production_cost_variance.assumptions_title')}
                >
                    {t('page.production_cost_variance.labor_note')}
                </PageBanner>
            ) : null}

            <ManufacturingDataTable<ProductionCostVarianceRow>
                columns={columns}
                data={pagedRows}
                meta={meta}
                table={table}
                isLoading={query.isLoading}
                entityName={t('page.production_cost_variance.title')}
                hideSearch
                defaultColumnVisibility={{ flag: false }}
                emptyState={
                    <ManufacturingEmptyState
                        title={t('page.production_cost_variance.empty_title')}
                        description={t(
                            'page.production_cost_variance.empty_description',
                        )}
                    />
                }
                onResetFilters={() => {
                    setStartDate(initialRange.start);
                    setEndDate(initialRange.end);
                    setBranchId('');
                    table.setPage(1);
                }}
            />
        </ManufacturingPageShell>
    );
}
