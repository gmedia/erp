'use client';

import { KpiCard } from '@/components/common/KpiCard';
import { PageBanner } from '@/components/common/PageBanner';
import { formatProjectAmount } from '@/components/projects/ProjectMoney';
import { useTranslation } from '@/contexts/i18n-context';
import {
    BadgePercent,
    Banknote,
    Coins,
    FileSignature,
    PiggyBank,
    ReceiptText,
} from 'lucide-react';
import { formatProfitabilityPercent } from './Columns';
import type { ProjectProfitabilityTotals } from './types';

/** Margin negatif (rugi) ditandai warna destruktif; nilai string desimal dari API, tanpa konversi angka. */
function isLoss(value: string): boolean {
    return value.startsWith('-') && !/^-0(\.0+)?$/.test(value);
}

/** KPI ringkasan atas seluruh hasil filter; 2 kolom di ponsel, 3 di desktop. */
export function ProfitabilityKpis({
    totals,
    isLoading = false,
}: Readonly<{
    totals: ProjectProfitabilityTotals | undefined;
    isLoading?: boolean;
}>) {
    const { t } = useTranslation();

    if (!totals) {
        // Ringkasan selalu dikirim server (nol bila tidak ada baris), jadi tanpa data setelah selesai
        // memuat berarti permintaan gagal: tampilkan error eksplisit, bukan KPI yang hilang diam-diam.
        return isLoading ? null : (
            <PageBanner
                tone="destructive"
                title={t('page.project_profitability.load_error_title')}
            >
                <span data-testid="profitability-kpi-error">
                    {t('page.project_profitability.load_error')}
                </span>
            </PageBanner>
        );
    }

    const items = [
        {
            key: 'contract',
            title: t('page.project_profitability.kpi.contract_value'),
            icon: FileSignature,
            value: formatProjectAmount(totals.contract_value),
            iconColor: 'text-muted-foreground',
        },
        {
            key: 'budget',
            title: t('page.project_profitability.kpi.budget'),
            icon: PiggyBank,
            value: formatProjectAmount(totals.budget_amount),
            iconColor: 'text-info',
        },
        {
            key: 'cost',
            title: t('page.project_profitability.kpi.actual_cost'),
            icon: ReceiptText,
            value: formatProjectAmount(totals.total_actual_cost),
            iconColor: 'text-warning',
        },
        {
            key: 'revenue',
            title: t('page.project_profitability.kpi.revenue'),
            icon: Banknote,
            value: formatProjectAmount(totals.recognized_revenue),
            iconColor: 'text-success',
        },
        {
            key: 'margin',
            title: t('page.project_profitability.kpi.margin'),
            icon: Coins,
            value: formatProjectAmount(totals.gross_margin),
            iconColor: isLoss(totals.gross_margin)
                ? 'text-destructive-foreground'
                : 'text-success',
        },
        {
            key: 'margin_percent',
            title: t('page.project_profitability.kpi.margin_percent'),
            icon: BadgePercent,
            value: formatProfitabilityPercent(totals.gross_margin_percent),
            iconColor: isLoss(totals.gross_margin)
                ? 'text-destructive-foreground'
                : 'text-success',
        },
    ];

    return (
        <div
            className="grid grid-cols-2 gap-3 px-2 lg:grid-cols-3"
            data-testid="project-profitability-kpis"
        >
            {items.map((item) => (
                <KpiCard
                    key={item.key}
                    title={item.title}
                    icon={item.icon}
                    formattedValue={item.value}
                    iconColor={item.iconColor}
                    valueClassName="max-md:text-sm max-md:leading-tight max-md:break-words"
                />
            ))}
        </div>
    );
}
