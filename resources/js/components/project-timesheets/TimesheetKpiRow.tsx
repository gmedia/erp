'use client';

import { KpiGrid } from '@/components/projects/ProjectKpiRow';
import { useTranslation } from '@/contexts/i18n-context';
import { formatNumberByRegionalSettings } from '@/utils/number-format';
import { CircleCheckBig, Clock, ReceiptText, Timer } from 'lucide-react';
import type { TimesheetKpis } from './timesheet-api';

const fmt = (value: number) =>
    formatNumberByRegionalSettings(value, { maximumFractionDigits: 2 });

export function TimesheetKpiRow({ kpis }: Readonly<{ kpis: TimesheetKpis }>) {
    const { t } = useTranslation();

    return (
        <KpiGrid
            items={[
                {
                    key: 'total_hours',
                    title: t('page.project_timesheets.kpi.total_hours'),
                    icon: Clock,
                    value: fmt(kpis.totalHours),
                    iconColor: 'text-muted-foreground',
                },
                {
                    key: 'billable_hours',
                    title: t('page.project_timesheets.kpi.billable_hours'),
                    icon: ReceiptText,
                    value: fmt(kpis.billableHours),
                    iconColor: 'text-success',
                },
                {
                    key: 'awaiting',
                    title: t('page.project_timesheets.kpi.awaiting_approval'),
                    icon: Timer,
                    value: String(kpis.awaitingApproval),
                    iconColor: 'text-warning',
                },
                {
                    key: 'approved',
                    title: t('page.project_timesheets.kpi.approved'),
                    icon: CircleCheckBig,
                    value: String(kpis.approved),
                    iconColor: 'text-success',
                },
            ]}
        />
    );
}
