'use client';

import { KpiCard } from '@/components/common/KpiCard';
import { Skeleton } from '@/components/ui/skeleton';
import { useTranslation } from '@/contexts/i18n-context';
import axiosInstance from '@/lib/axios';
import { formatNumberByRegionalSettings } from '@/utils/number-format';
import { useQuery } from '@tanstack/react-query';
import {
    CircleCheck,
    Hourglass,
    PauseCircle,
    TriangleAlert,
} from 'lucide-react';
import {
    SUBSCRIPTION_API,
    SUBSCRIPTION_QUERY_KEY,
} from './subscription-helpers';

const KPI_STATUSES = ['active', 'trial', 'paused', 'past_due'] as const;

type KpiStatus = (typeof KPI_STATUSES)[number];

const KPI_ICONS = {
    active: { icon: CircleCheck, color: 'text-success' },
    trial: { icon: Hourglass, color: 'text-info' },
    paused: { icon: PauseCircle, color: 'text-warning' },
    past_due: { icon: TriangleAlert, color: 'text-destructive-foreground' },
} as const;

async function fetchStatusCount(status: KpiStatus): Promise<number> {
    const response = await axiosInstance.get<{ meta?: { total?: number } }>(
        SUBSCRIPTION_API,
        { params: { status, per_page: 1 } },
    );
    return response.data.meta?.total ?? 0;
}

/** Kartu ringkasan jumlah langganan per status (aktif, percobaan, jeda, menunggak). */
export function SubscriptionKpiCards() {
    const { t } = useTranslation();
    const { data, isLoading, isError } = useQuery({
        queryKey: [...SUBSCRIPTION_QUERY_KEY, 'kpi'],
        queryFn: async () => {
            const counts = await Promise.all(
                KPI_STATUSES.map(fetchStatusCount),
            );
            return Object.fromEntries(
                KPI_STATUSES.map((status, index) => [status, counts[index]]),
            ) as Record<KpiStatus, number>;
        },
    });

    if (isError) {
        return (
            <p
                className="text-sm text-destructive-foreground"
                role="alert"
                data-testid="subscription-kpis-error"
            >
                {t('page.subscriptions.kpi.load_failed')}
            </p>
        );
    }

    return (
        <div
            className="grid grid-cols-2 gap-3 lg:grid-cols-4"
            data-testid="subscription-kpis"
        >
            {KPI_STATUSES.map((status) =>
                isLoading || !data ? (
                    <Skeleton key={status} className="h-24 w-full" />
                ) : (
                    <KpiCard
                        key={status}
                        title={t(`page.subscriptions.kpi.${status}`)}
                        icon={KPI_ICONS[status].icon}
                        iconColor={KPI_ICONS[status].color}
                        formattedValue={formatNumberByRegionalSettings(
                            data[status],
                        )}
                    />
                ),
            )}
        </div>
    );
}
