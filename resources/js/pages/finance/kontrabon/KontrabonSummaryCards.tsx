'use client';

import { KpiCard } from '@/components/common/KpiCard';
import { Skeleton } from '@/components/ui/skeleton';
import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { toDateInputValue } from '@/utils/date-format';
import { useQuery } from '@tanstack/react-query';
import { CalendarClock, Clock, FileText } from 'lucide-react';
import {
    KONTRABON_ENDPOINT,
    KONTRABON_QUERY_KEY,
    type Kontrabon,
} from './kontrabon-helpers';

interface ListResponse {
    data: Kontrabon[];
    meta?: { total?: number };
}

async function countKontrabons(status: string): Promise<number> {
    const response = await axios.get<ListResponse>(KONTRABON_ENDPOINT, {
        params: { status, per_page: 1 },
    });

    return response.data.meta?.total ?? response.data.data.length;
}

async function fetchAcknowledged(): Promise<Kontrabon[]> {
    const response = await axios.get<ListResponse>(KONTRABON_ENDPOINT, {
        params: { status: 'acknowledged', per_page: 100 },
    });

    return response.data.data ?? [];
}

function upcomingCount(rows: Kontrabon[]): number {
    const start = toDateInputValue(new Date());
    const endDate = new Date();
    endDate.setDate(endDate.getDate() + 30);
    const end = toDateInputValue(endDate);

    return rows.filter(
        (row) =>
            row.agreed_due_date !== null &&
            row.agreed_due_date >= start &&
            row.agreed_due_date <= end,
    ).length;
}

export function KontrabonSummaryCards() {
    const { t } = useTranslation();
    const query = useQuery({
        queryKey: [...KONTRABON_QUERY_KEY, 'summary'],
        queryFn: async () => {
            const [draft, submitted, acknowledged, acknowledgedRows] =
                await Promise.all([
                    countKontrabons('draft'),
                    countKontrabons('submitted'),
                    countKontrabons('acknowledged'),
                    fetchAcknowledged(),
                ]);

            return {
                totalOpen: draft + submitted + acknowledged,
                pendingAck: draft + submitted,
                upcoming: upcomingCount(acknowledgedRows),
            };
        },
    });

    if (query.isError) {
        return (
            <p
                role="alert"
                className="rounded-xl bg-card p-4 text-center text-sm text-destructive-foreground"
            >
                {t('page.kontrabon.kpi.load_error')}
            </p>
        );
    }

    if (query.isLoading || !query.data) {
        return (
            <div className="grid gap-3 sm:grid-cols-3">
                {['total', 'pending', 'upcoming'].map((key) => (
                    <Skeleton key={key} className="h-24 w-full" />
                ))}
            </div>
        );
    }

    return (
        <div className="grid gap-3 sm:grid-cols-3" data-testid="kontrabon-kpis">
            <KpiCard
                title={t('page.kontrabon.kpi.total_open')}
                icon={FileText}
                iconColor="text-muted-foreground"
                formattedValue={String(query.data.totalOpen)}
            >
                <p className="mt-1 text-xs text-muted-foreground">
                    {t('page.kontrabon.kpi.total_open_hint')}
                </p>
            </KpiCard>
            <KpiCard
                title={t('page.kontrabon.kpi.pending_ack')}
                icon={Clock}
                iconColor="text-muted-foreground"
                formattedValue={String(query.data.pendingAck)}
            >
                <p className="mt-1 text-xs text-muted-foreground">
                    {t('page.kontrabon.kpi.pending_ack_hint')}
                </p>
            </KpiCard>
            <KpiCard
                title={t('page.kontrabon.kpi.upcoming_maturities')}
                icon={CalendarClock}
                iconColor="text-muted-foreground"
                formattedValue={String(query.data.upcoming)}
            >
                <p className="mt-1 text-xs text-muted-foreground">
                    {t('page.kontrabon.kpi.upcoming_hint')}
                </p>
            </KpiCard>
        </div>
    );
}
