'use client';

import { KpiCard } from '@/components/common/KpiCard';
import { useListTable } from '@/components/common/list-table';
import { ManufacturingDataTable } from '@/components/manufacturing/ManufacturingDataTable';
import {
    ManufacturingReportFilterBar,
    ManufacturingWorkCenterFilter,
} from '@/components/manufacturing/ManufacturingFilterBar';
import { ManufacturingPageShell } from '@/components/manufacturing/ManufacturingPageShell';
import { currentMonthRange } from '@/components/manufacturing/date-range';
import { manufacturingNumericColumn } from '@/components/manufacturing/manufacturing-columns';
import { paginateManufacturingRows } from '@/components/manufacturing/manufacturing-pagination';
import {
    ManufacturingEmptyState,
    ManufacturingErrorAlert,
} from '@/components/manufacturing/manufacturing-ui';
import { Badge } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import type {
    CrpResult,
    CrpWorkCenterRow,
} from '@/types/manufacturing-advanced';
import { formatDate, formatPercent } from '@/utils/formatters';
import { formatNumberByRegionalSettings } from '@/utils/number-format';
import { useQuery } from '@tanstack/react-query';
import type { ColumnDef } from '@tanstack/react-table';
import {
    AlertTriangle,
    CalendarClock,
    Clock,
    Factory,
    Gauge,
} from 'lucide-react';
import { useMemo, useState } from 'react';

function formatHours(value: string | number): string {
    return formatNumberByRegionalSettings(value, {
        maximumFractionDigits: 2,
    });
}

export default function CapacityRequirementsPlanningPage() {
    const { t } = useTranslation();
    const initialRange = useMemo(currentMonthRange, []);
    const table = useListTable(15);

    const [startDate, setStartDate] = useState(initialRange.start);
    const [endDate, setEndDate] = useState(initialRange.end);
    const [branchId, setBranchId] = useState('');
    const [workCenterId, setWorkCenterId] = useState('');

    const query = useQuery({
        queryKey: [
            'manufacturing-crp',
            startDate,
            endDate,
            branchId,
            workCenterId,
        ],
        queryFn: async () => {
            const { data } = await axios.get<{ data: CrpResult }>(
                '/api/manufacturing/crp',
                {
                    params: {
                        start_date: startDate,
                        end_date: endDate,
                        branch_id: branchId === '' ? undefined : branchId,
                        work_center_id:
                            workCenterId === '' ? undefined : workCenterId,
                    },
                },
            );

            return data.data;
        },
        enabled: startDate !== '' && endDate !== '',
    });

    const { pagedRows, meta } = paginateManufacturingRows(
        query.data?.work_centers ?? [],
        table,
    );

    const summary = query.data?.summary;

    const columns = useMemo<ColumnDef<CrpWorkCenterRow>[]>(
        () => [
            {
                id: 'work_center',
                header: t('page.manufacturing_crp.work_center'),
                meta: {
                    headerLabel: t('page.manufacturing_crp.work_center'),
                    identity: true,
                    mobile: 'title',
                    mobileLabel: t('page.manufacturing_crp.work_center'),
                },
                cell: ({ row }) => (
                    <div className="min-w-0">
                        <div className="font-medium text-foreground">
                            {row.original.code}
                        </div>
                        <div className="max-w-56 truncate text-xs text-muted-foreground">
                            {row.original.name}
                        </div>
                    </div>
                ),
            },
            manufacturingNumericColumn<CrpWorkCenterRow>(
                'available_hours',
                t('page.manufacturing_crp.available_hours'),
                (row) => formatHours(row.available_hours),
            ),
            manufacturingNumericColumn<CrpWorkCenterRow>(
                'planned_load_hours',
                t('page.manufacturing_crp.planned_load_hours'),
                (row) => formatHours(row.planned_load_hours),
            ),
            manufacturingNumericColumn<CrpWorkCenterRow>(
                'utilization_pct',
                t('page.manufacturing_crp.utilization'),
                (row) =>
                    formatPercent(row.utilization_pct, {
                        minimumFractionDigits: 0,
                        maximumFractionDigits: 2,
                    }),
            ),
            manufacturingNumericColumn<CrpWorkCenterRow>(
                'overload_hours',
                t('page.manufacturing_crp.overload_hours'),
                (row) =>
                    row.is_overloaded ? formatHours(row.overload_hours) : '—',
            ),
            {
                id: 'status',
                header: t('page.manufacturing_crp.status'),
                meta: {
                    headerLabel: t('page.manufacturing_crp.status'),
                    mobile: 'badge',
                    mobileLabel: t('page.manufacturing_crp.status'),
                },
                cell: ({ row }) =>
                    row.original.is_overloaded ? (
                        <Badge variant="destructive-soft">
                            {t('page.manufacturing_crp.overloaded')}
                        </Badge>
                    ) : (
                        <Badge variant="success">
                            {t('page.manufacturing_crp.within_capacity')}
                        </Badge>
                    ),
            },
            {
                id: 'orders',
                header: t('page.manufacturing_crp.orders'),
                meta: {
                    headerLabel: t('page.manufacturing_crp.orders'),
                    mobile: 'detail',
                    mobileLabel: t('page.manufacturing_crp.orders'),
                },
                cell: ({ row }) =>
                    row.original.orders.length === 0 ? (
                        <span className="text-xs text-muted-foreground">
                            {t('page.manufacturing_crp.no_orders')}
                        </span>
                    ) : (
                        <div className="flex flex-col gap-0.5 text-xs">
                            {row.original.orders.slice(0, 3).map((order) => (
                                <span
                                    key={order.production_order_ulid}
                                    className="whitespace-nowrap"
                                >
                                    {order.order_number} ·{' '}
                                    {t('page.manufacturing_crp.order_hours', {
                                        hours: formatHours(order.hours),
                                    })}
                                </span>
                            ))}
                            {row.original.orders.length > 3 ? (
                                <span className="text-muted-foreground">
                                    {t('page.manufacturing_crp.more_orders', {
                                        count: String(
                                            row.original.orders.length - 3,
                                        ),
                                    })}
                                </span>
                            ) : null}
                        </div>
                    ),
            },
        ],
        [t],
    );

    return (
        <ManufacturingPageShell
            title={t('page.manufacturing_crp.title')}
            description={t('page.manufacturing_crp.description')}
            meta={
                query.data
                    ? t('page.manufacturing_crp.period', {
                          start: formatDate(query.data.period.start_date),
                          end: formatDate(query.data.period.end_date),
                          days: String(query.data.period.days),
                      })
                    : undefined
            }
        >
            <div className="grid grid-cols-2 gap-3 lg:grid-cols-5">
                <KpiCard
                    title={t('page.manufacturing_crp.summary_work_centers')}
                    icon={Factory}
                    formattedValue={String(summary?.total_work_centers ?? 0)}
                    iconColor="text-primary"
                />
                <KpiCard
                    title={t('page.manufacturing_crp.summary_overloaded')}
                    icon={AlertTriangle}
                    formattedValue={String(
                        summary?.overloaded_work_centers ?? 0,
                    )}
                    iconColor="text-warning"
                />
                <KpiCard
                    title={t('page.manufacturing_crp.summary_available_hours')}
                    icon={Clock}
                    formattedValue={formatHours(
                        summary?.total_available_hours ?? '0',
                    )}
                    iconColor="text-info"
                />
                <KpiCard
                    title={t(
                        'page.manufacturing_crp.summary_planned_load_hours',
                    )}
                    icon={CalendarClock}
                    formattedValue={formatHours(
                        summary?.total_planned_load_hours ?? '0',
                    )}
                    iconColor="text-primary"
                />
                <KpiCard
                    title={t('page.manufacturing_crp.summary_utilization')}
                    icon={Gauge}
                    formattedValue={formatPercent(
                        summary?.overall_utilization_pct ?? 0,
                        {
                            minimumFractionDigits: 0,
                            maximumFractionDigits: 2,
                        },
                    )}
                    iconColor="text-success"
                />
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
                extra={
                    <div className="w-full lg:w-64">
                        <ManufacturingWorkCenterFilter
                            value={workCenterId}
                            onChange={(value) => {
                                setWorkCenterId(value);
                                table.setPage(1);
                            }}
                        />
                    </div>
                }
            />

            {query.isError ? (
                <ManufacturingErrorAlert
                    error={query.error}
                    onRetry={() => void query.refetch()}
                    title={t('page.manufacturing_crp.load_error')}
                />
            ) : null}

            <ManufacturingDataTable<CrpWorkCenterRow>
                columns={columns}
                data={pagedRows}
                meta={meta}
                table={table}
                isLoading={query.isLoading}
                entityName={t('page.manufacturing_crp.title')}
                hideSearch
                emptyState={
                    <ManufacturingEmptyState
                        title={t('page.manufacturing_crp.empty_title')}
                        description={t(
                            'page.manufacturing_crp.empty_description',
                        )}
                    />
                }
                onResetFilters={() => {
                    setStartDate(initialRange.start);
                    setEndDate(initialRange.end);
                    setBranchId('');
                    setWorkCenterId('');
                    table.setPage(1);
                }}
            />
        </ManufacturingPageShell>
    );
}
