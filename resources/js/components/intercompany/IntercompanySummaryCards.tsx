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

/** KPI halaman antar perusahaan; dua kolom di ponsel (kartu ringkas) dan empat kolom di desktop. */
export function IntercompanySummaryCards() {
    const { t } = useTranslation();
    const summary = useIntercompanySummary();
    const reconciliation = useIntercompanyReconciliation({});

    if (summary.isError) {
        return (
            <p
                role="alert"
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
    // Jangan tampilkan "0" hijau bila rekonsiliasi gagal/belum selesai dimuat: itu menyiratkan semua cocok.
    const unmatchedCount = reconciliation.data?.totals.mismatch_count;
    const unmatchedKnown = unmatchedCount !== undefined;
    const unmatched = unmatchedCount ?? 0;
    let unmatchedIconColor = 'text-muted-foreground';
    if (reconciliation.isError) {
        unmatchedIconColor = 'text-destructive-foreground';
    } else if (unmatchedKnown) {
        unmatchedIconColor =
            unmatched > 0 ? 'text-destructive-foreground' : 'text-success';
    }

    return (
        <div className="flex flex-col gap-2">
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
                    iconColor={unmatchedIconColor}
                    formattedValue={unmatchedKnown ? String(unmatched) : '-'}
                />
            </div>
            {reconciliation.isError ? (
                <p
                    role="alert"
                    className="rounded-lg border border-border bg-card p-3 text-center text-sm text-destructive-foreground"
                    data-testid="intercompany-kpi-unmatched-error"
                >
                    {t('page.intercompany.kpi.unmatched_load_error')}
                </p>
            ) : null}
        </div>
    );
}
