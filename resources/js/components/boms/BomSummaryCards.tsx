'use client';

import { KpiCard } from '@/components/common/KpiCard';
import { useTranslation } from '@/contexts/i18n-context';
import axiosInstance from '@/lib/axios';
import type { BomSummary } from '@/types/manufacturing-bom';
import { formatNumberByRegionalSettings } from '@/utils/number-format';
import { useQuery } from '@tanstack/react-query';
import { CircleCheck, Layers, ListTree, PencilLine } from 'lucide-react';
import { BOM_API_ENDPOINT, BOM_QUERY_KEY } from './bom-helpers';

const EMPTY_SUMMARY: BomSummary = {
    total_boms: 0,
    active_versions: 0,
    draft_versions: 0,
    avg_components: '0.0',
};

/** Ringkasan KPI BOM dari `summary` respons daftar (tidak terpengaruh filter pencarian). */
export function BomSummaryCards() {
    const { t } = useTranslation();
    const { data } = useQuery<BomSummary>({
        queryKey: [...BOM_QUERY_KEY, 'summary'],
        queryFn: async () => {
            const response = await axiosInstance.get(BOM_API_ENDPOINT, {
                params: { per_page: 1 },
            });

            return (response.data?.summary as BomSummary) ?? EMPTY_SUMMARY;
        },
    });
    const summary = data ?? EMPTY_SUMMARY;
    const count = (value: number) => formatNumberByRegionalSettings(value);

    return (
        <div
            className="grid grid-cols-2 gap-3 lg:grid-cols-4"
            data-testid="bom-summary-cards"
        >
            <KpiCard
                title={t('page.boms.kpi.total')}
                icon={ListTree}
                iconColor="text-muted-foreground"
                formattedValue={count(summary.total_boms)}
            />
            <KpiCard
                title={t('page.boms.kpi.active')}
                icon={CircleCheck}
                iconColor="text-success"
                formattedValue={count(summary.active_versions)}
            />
            <KpiCard
                title={t('page.boms.kpi.draft')}
                icon={PencilLine}
                iconColor="text-warning"
                formattedValue={count(summary.draft_versions)}
            />
            <KpiCard
                title={t('page.boms.kpi.avg_components')}
                icon={Layers}
                iconColor="text-info"
                formattedValue={formatNumberByRegionalSettings(
                    summary.avg_components,
                    { maximumFractionDigits: 1 },
                )}
            />
        </div>
    );
}
