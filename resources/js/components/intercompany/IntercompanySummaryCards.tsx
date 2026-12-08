'use client';

import { KpiCard } from '@/components/common/KpiCard';
import { Skeleton } from '@/components/ui/skeleton';
import { useTranslation } from '@/contexts/i18n-context';
import { FORMAT_LOCALE } from '@/utils/formatters';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import {
    AlertTriangle,
    CheckCheck,
    Clock,
    GitCompareArrows,
} from 'lucide-react';
import { useIntercompanyReconciliation } from './useIntercompanyReconciliation';
import { useIntercompanySummary } from './useIntercompanySummary';

/** KPI halaman antar perusahaan; satu kolom di ponsel agar tidak overflow pada 390px. */
export function IntercompanySummaryCards() {
    const { t } = useTranslation();
    const summary = useIntercompanySummary();
    const reconciliation = useIntercompanyReconciliation({});

    if (summary.isError) {
        return (
            <p
                className="rounded-lg border border-border bg-card p-4 text-center text-sm text-destructive-foreground"
                data-testid="intercompany-kpis-error"
            >
                {t('page.intercompany.kpi.load_error')}
            </p>
        );
    }

    if (summary.isLoading || !summary.data) {
        return (
            <div className="grid grid-cols-2 gap-2 sm:gap-4 lg:grid-cols-4">
                {['total', 'pending', 'volume', 'unmatched'].map((key) => (
                    <Skeleton key={key} className="h-24 w-full sm:h-28" />
                ))}
            </div>
        );
    }

    const volume =
        summary.data.postedVolume.length === 0
            ? '-'
            : summary.data.postedVolume
                  .map((row) =>
                      formatCurrencyByRegionalSettings(row.amount, {
                          locale: FORMAT_LOCALE,
                          currency: row.currency,
                          minimumFractionDigits: 0,
                          maximumFractionDigits: 2,
                      }),
                  )
                  .join(' · ');
    const unmatched = reconciliation.data?.totals.mismatch_count ?? 0;

    return (
        <div
            className="grid grid-cols-2 gap-2 sm:gap-4 lg:grid-cols-4"
            data-testid="intercompany-kpis"
        >
            <KpiCard
                title={t('page.intercompany.kpi.total')}
                icon={GitCompareArrows}
                iconColor="text-info"
                formattedValue={String(summary.data.total)}
            />
            <KpiCard
                title={t('page.intercompany.kpi.pending')}
                icon={Clock}
                iconColor="text-warning"
                formattedValue={String(summary.data.pending)}
            />
            <KpiCard
                title={t('page.intercompany.kpi.posted_volume')}
                icon={CheckCheck}
                iconColor="text-success"
                formattedValue={volume}
                valueClassName="text-base break-words sm:text-lg min-[1400px]:text-lg"
            />
            <KpiCard
                title={t('page.intercompany.kpi.unmatched')}
                icon={AlertTriangle}
                iconColor={
                    unmatched > 0
                        ? 'text-destructive-foreground'
                        : 'text-success'
                }
                formattedValue={String(unmatched)}
            />
        </div>
    );
}
