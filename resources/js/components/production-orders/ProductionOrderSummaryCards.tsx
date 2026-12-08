'use client';

import { KpiCard } from '@/components/common/KpiCard';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { useTranslation } from '@/contexts/i18n-context';
import axiosInstance from '@/lib/axios';
import type { ProductionOrderSummary } from '@/types/manufacturing-production-order';
import { parseApiError } from '@/utils/errorHandling';
import { formatNumberByRegionalSettings } from '@/utils/number-format';
import { useQuery } from '@tanstack/react-query';
import { CircleCheck, Cog, FileText, Send } from 'lucide-react';
import {
    PRODUCTION_ORDER_API_ENDPOINT,
    PRODUCTION_ORDER_QUERY_KEY,
} from './production-order-helpers';

/** Ringkasan KPI perintah produksi dari `summary` respons daftar (tidak terpengaruh filter). */
export function ProductionOrderSummaryCards() {
    const { t } = useTranslation();
    const { data, isError, error } = useQuery<ProductionOrderSummary>({
        queryKey: [...PRODUCTION_ORDER_QUERY_KEY, 'summary'],
        queryFn: async () => {
            const response = await axiosInstance.get(
                PRODUCTION_ORDER_API_ENDPOINT,
                { params: { per_page: 1 } },
            );

            return response.data?.summary as ProductionOrderSummary;
        },
    });
    // Galat (403/500/jaringan) tampil eksplisit dengan nilai "-", bukan 0 yang menyesatkan.
    const count = (value: number | undefined) =>
        isError || value === undefined
            ? '-'
            : formatNumberByRegionalSettings(value);

    return (
        <div className="space-y-2">
            {isError ? (
                <Alert
                    variant="destructive"
                    role="alert"
                    data-testid="production-order-summary-error"
                >
                    <AlertDescription>
                        {t('page.production_orders.error.summary')}{' '}
                        {parseApiError(error).message}
                    </AlertDescription>
                </Alert>
            ) : null}
            <div
                className="grid grid-cols-2 gap-3 lg:grid-cols-4"
                data-testid="production-order-summary-cards"
            >
                <KpiCard
                    title={t('page.production_orders.kpi.draft')}
                    icon={FileText}
                    iconColor="text-muted-foreground"
                    formattedValue={count(data?.draft)}
                />
                <KpiCard
                    title={t('page.production_orders.kpi.released')}
                    icon={Send}
                    iconColor="text-info"
                    formattedValue={count(data?.released)}
                />
                <KpiCard
                    title={t('page.production_orders.kpi.in_progress')}
                    icon={Cog}
                    iconColor="text-warning"
                    formattedValue={count(data?.in_progress)}
                />
                <KpiCard
                    title={t('page.production_orders.kpi.completed')}
                    icon={CircleCheck}
                    iconColor="text-success"
                    formattedValue={count(data?.completed)}
                />
            </div>
        </div>
    );
}
