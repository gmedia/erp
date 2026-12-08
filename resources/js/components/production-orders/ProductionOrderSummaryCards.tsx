'use client';

import { KpiCard } from '@/components/common/KpiCard';
import { useTranslation } from '@/contexts/i18n-context';
import axiosInstance from '@/lib/axios';
import type { ProductionOrderSummary } from '@/types/manufacturing-production-order';
import { formatNumberByRegionalSettings } from '@/utils/number-format';
import { useQuery } from '@tanstack/react-query';
import { CircleCheck, Cog, FileText, Send } from 'lucide-react';
import {
    PRODUCTION_ORDER_API_ENDPOINT,
    PRODUCTION_ORDER_QUERY_KEY,
} from './production-order-helpers';

const EMPTY_SUMMARY: ProductionOrderSummary = {
    total: 0,
    draft: 0,
    released: 0,
    in_progress: 0,
    completed: 0,
    cancelled: 0,
};

/** Ringkasan KPI perintah produksi dari `summary` respons daftar (tidak terpengaruh filter). */
export function ProductionOrderSummaryCards() {
    const { t } = useTranslation();
    const { data } = useQuery<ProductionOrderSummary>({
        queryKey: [...PRODUCTION_ORDER_QUERY_KEY, 'summary'],
        queryFn: async () => {
            const response = await axiosInstance.get(
                PRODUCTION_ORDER_API_ENDPOINT,
                { params: { per_page: 1 } },
            );

            return (
                (response.data?.summary as ProductionOrderSummary) ??
                EMPTY_SUMMARY
            );
        },
    });
    const summary = data ?? EMPTY_SUMMARY;
    const count = (value: number) => formatNumberByRegionalSettings(value);

    return (
        <div
            className="grid grid-cols-2 gap-3 lg:grid-cols-4"
            data-testid="production-order-summary-cards"
        >
            <KpiCard
                title={t('page.production_orders.kpi.draft')}
                icon={FileText}
                iconColor="text-muted-foreground"
                formattedValue={count(summary.draft)}
            />
            <KpiCard
                title={t('page.production_orders.kpi.released')}
                icon={Send}
                iconColor="text-info"
                formattedValue={count(summary.released)}
            />
            <KpiCard
                title={t('page.production_orders.kpi.in_progress')}
                icon={Cog}
                iconColor="text-warning"
                formattedValue={count(summary.in_progress)}
            />
            <KpiCard
                title={t('page.production_orders.kpi.completed')}
                icon={CircleCheck}
                iconColor="text-success"
                formattedValue={count(summary.completed)}
            />
        </div>
    );
}
