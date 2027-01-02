'use client';

import {
    FinanceAmountCell,
    FinanceDateCell,
    financeActionsColumn,
    financeColumn,
    financeColumnLabel,
} from '@/components/finance/finance-columns';
import { Badge } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/i18n-context';
import { FORMAT_LOCALE } from '@/utils/formatters';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import type { ColumnDef } from '@tanstack/react-table';
import { Link } from 'react-router-dom';
import { isScheduleDue, type AssetMaintenanceSchedule } from './types';

const I18N_PREFIX = 'asset_maintenance_schedule';

export function ScheduleStatusBadge({
    schedule,
}: Readonly<{ schedule: AssetMaintenanceSchedule }>) {
    const { t } = useTranslation();

    if (!schedule.is_active) {
        return (
            <Badge variant="secondary">
                {t(`${I18N_PREFIX}.status.inactive`)}
            </Badge>
        );
    }

    if (isScheduleDue(schedule)) {
        return (
            <Badge variant="warning">{t(`${I18N_PREFIX}.due_state.due`)}</Badge>
        );
    }

    return <Badge variant="success">{t(`${I18N_PREFIX}.status.active`)}</Badge>;
}

function FrequencyCell({
    schedule,
}: Readonly<{ schedule: AssetMaintenanceSchedule }>) {
    const { t } = useTranslation();

    if (schedule.frequency === 'custom_days' && schedule.interval_days) {
        return (
            <span>
                {t(`${I18N_PREFIX}.frequency.custom_days_value`).replace(
                    '{days}',
                    String(schedule.interval_days),
                )}
            </span>
        );
    }

    return <span>{t(`${I18N_PREFIX}.frequency.${schedule.frequency}`)}</span>;
}

function AssetCell({
    schedule,
}: Readonly<{ schedule: AssetMaintenanceSchedule }>) {
    if (!schedule.asset) {
        return <span>—</span>;
    }

    return (
        <Link
            to={`/assets/${schedule.asset.ulid}`}
            className="flex max-w-52 min-w-0 flex-col hover:underline max-md:max-w-none"
        >
            <span className="truncate font-medium text-foreground">
                {schedule.asset.name}
            </span>
            <span className="font-mono text-xs text-muted-foreground">
                {schedule.asset.asset_code}
            </span>
        </Link>
    );
}

export const assetMaintenanceScheduleColumns: ColumnDef<AssetMaintenanceSchedule>[] =
    [
        financeColumn<AssetMaintenanceSchedule>({
            id: 'title',
            label: financeColumnLabel(I18N_PREFIX, 'title', 'Schedule'),
            accessorKey: 'title',
            mobile: 'title',
            identity: true,
            cell: (schedule) => (
                <div className="max-w-60 min-w-0 max-md:max-w-none">
                    <div
                        className="truncate font-medium text-foreground"
                        title={schedule.title}
                    >
                        {schedule.title}
                    </div>
                    {schedule.assigned_to_employee ? (
                        <div className="truncate text-xs text-muted-foreground">
                            {schedule.assigned_to_employee.name}
                        </div>
                    ) : null}
                </div>
            ),
        }),
        financeColumn<AssetMaintenanceSchedule>({
            id: 'asset',
            label: financeColumnLabel(I18N_PREFIX, 'asset', 'Asset'),
            accessorFn: (schedule) => schedule.asset?.name ?? '',
            mobile: 'subtitle',
            cell: (schedule) => <AssetCell schedule={schedule} />,
        }),
        financeColumn<AssetMaintenanceSchedule>({
            id: 'maintenance_type',
            label: financeColumnLabel(I18N_PREFIX, 'type', 'Type'),
            accessorKey: 'maintenance_type',
            mobile: 'detail',
            cell: (schedule) => <TypeBadge type={schedule.maintenance_type} />,
        }),
        financeColumn<AssetMaintenanceSchedule>({
            id: 'frequency',
            label: financeColumnLabel(I18N_PREFIX, 'frequency', 'Frequency'),
            accessorKey: 'frequency',
            mobile: 'detail',
            cell: (schedule) => <FrequencyCell schedule={schedule} />,
        }),
        financeColumn<AssetMaintenanceSchedule>({
            id: 'next_due_date',
            label: financeColumnLabel(I18N_PREFIX, 'next_due_date', 'Next due'),
            accessorKey: 'next_due_date',
            mobile: 'detail',
            cell: (schedule) => (
                <FinanceDateCell value={schedule.next_due_date} />
            ),
        }),
        financeColumn<AssetMaintenanceSchedule>({
            id: 'last_generated_for_date',
            label: financeColumnLabel(
                I18N_PREFIX,
                'last_generated',
                'Last generated',
            ),
            accessorKey: 'last_generated_for_date',
            mobile: 'hidden',
            cell: (schedule) => (
                <FinanceDateCell value={schedule.last_generated_for_date} />
            ),
        }),
        financeColumn<AssetMaintenanceSchedule>({
            id: 'estimated_cost',
            label: financeColumnLabel(
                I18N_PREFIX,
                'estimated_cost',
                'Est. cost',
            ),
            accessorKey: 'estimated_cost',
            mobile: 'amount',
            numeric: true,
            cell: (schedule) => {
                if (schedule.estimated_cost === null) {
                    return <FinanceAmountCell>—</FinanceAmountCell>;
                }
                const cost = Number(schedule.estimated_cost);
                return (
                    <FinanceAmountCell>
                        {Number.isNaN(cost)
                            ? '—'
                            : formatCurrencyByRegionalSettings(cost, {
                                  locale: FORMAT_LOCALE,
                                  minimumFractionDigits: 0,
                              })}
                    </FinanceAmountCell>
                );
            },
        }),
        financeColumn<AssetMaintenanceSchedule>({
            id: 'is_active',
            label: financeColumnLabel(I18N_PREFIX, 'status', 'Status'),
            accessorKey: 'is_active',
            mobile: 'badge',
            cell: (schedule) => <ScheduleStatusBadge schedule={schedule} />,
        }),
        financeActionsColumn<AssetMaintenanceSchedule>(),
    ];

function TypeBadge({
    type,
}: Readonly<{ type: AssetMaintenanceSchedule['maintenance_type'] }>) {
    const { t } = useTranslation();

    return <Badge variant="outline">{t(`${I18N_PREFIX}.type.${type}`)}</Badge>;
}
