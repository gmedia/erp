'use client';

import { KpiCard } from '@/components/common/KpiCard';
import { Skeleton } from '@/components/ui/skeleton';
import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { toDateInputValue } from '@/utils/date-format';
import { formatCurrency } from '@/utils/formatters';
import { useQuery } from '@tanstack/react-query';
import { AlertTriangle, CalendarClock, HandCoins, Wallet } from 'lucide-react';
import {
    POST_DATED_CHECK_ENDPOINT,
    POST_DATED_CHECK_QUERY_KEY,
    type PostDatedCheck,
} from './post-dated-checks-helpers';

interface ListResponse {
    data: PostDatedCheck[];
    meta?: { total?: number };
}

const KPI_CARD_WRAPPER =
    'max-md:[&_[data-slot=card]]:h-full max-md:[&_[data-slot=card-header]]:min-h-16 max-md:[&_[data-slot=card-header]]:items-start';

async function fetchUncleared(
    direction: 'receivable' | 'payable',
): Promise<PostDatedCheck[]> {
    const statuses = ['received', 'deposited'];
    const responses = await Promise.all(
        statuses.map((status) =>
            axios.get<ListResponse>(POST_DATED_CHECK_ENDPOINT, {
                params: { direction, status, per_page: 100 },
            }),
        ),
    );

    return responses.flatMap((response) => response.data.data ?? []);
}

async function fetchBouncedCount(): Promise<number> {
    const response = await axios.get<ListResponse>(POST_DATED_CHECK_ENDPOINT, {
        params: { status: 'bounced', per_page: 1 },
    });

    return response.data.meta?.total ?? response.data.data.length;
}

function sumBaseAmount(rows: PostDatedCheck[]): number {
    return rows.reduce((total, row) => total + Number(row.base_amount), 0);
}

function maturingWithinSevenDays(rows: PostDatedCheck[]): number {
    const start = toDateInputValue(new Date());
    const endDate = new Date();
    endDate.setDate(endDate.getDate() + 7);
    const end = toDateInputValue(endDate);

    return rows.filter(
        (row) => row.maturity_date >= start && row.maturity_date <= end,
    ).length;
}

export function PostDatedCheckSummaryCards() {
    const { t } = useTranslation();
    const query = useQuery({
        queryKey: [...POST_DATED_CHECK_QUERY_KEY, 'summary'],
        queryFn: async () => {
            const [receivable, payable, bounced] = await Promise.all([
                fetchUncleared('receivable'),
                fetchUncleared('payable'),
                fetchBouncedCount(),
            ]);

            return {
                unclearedAr: sumBaseAmount(receivable),
                unclearedAp: sumBaseAmount(payable),
                maturing: maturingWithinSevenDays([...receivable, ...payable]),
                bounced,
            };
        },
    });

    if (query.isError) {
        return (
            <p
                role="alert"
                className="rounded-xl bg-card p-4 text-center text-sm text-destructive-foreground"
            >
                {t('page.post_dated_checks.kpi.load_error')}
            </p>
        );
    }

    if (query.isLoading || !query.data) {
        return (
            <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                {['ar', 'ap', 'maturing', 'bounced'].map((key) => (
                    <Skeleton key={key} className="h-24 w-full" />
                ))}
            </div>
        );
    }

    return (
        <div
            className="grid grid-cols-2 gap-3 lg:grid-cols-4"
            data-testid="post-dated-checks-kpis"
        >
            <div className={KPI_CARD_WRAPPER}>
                <KpiCard
                    title={t('page.post_dated_checks.kpi.uncleared_ar')}
                    icon={HandCoins}
                    iconColor="text-muted-foreground"
                    formattedValue={formatCurrency(query.data.unclearedAr)}
                    valueClassName="text-base break-words sm:text-lg min-[1400px]:text-lg"
                >
                    <p className="mt-1 text-xs text-muted-foreground">
                        {t('page.post_dated_checks.kpi.uncleared_ar_hint')}
                    </p>
                </KpiCard>
            </div>
            <div className={KPI_CARD_WRAPPER}>
                <KpiCard
                    title={t('page.post_dated_checks.kpi.uncleared_ap')}
                    icon={Wallet}
                    iconColor="text-muted-foreground"
                    formattedValue={formatCurrency(query.data.unclearedAp)}
                    valueClassName="text-base break-words sm:text-lg min-[1400px]:text-lg"
                >
                    <p className="mt-1 text-xs text-muted-foreground">
                        {t('page.post_dated_checks.kpi.uncleared_ap_hint')}
                    </p>
                </KpiCard>
            </div>
            <div className={KPI_CARD_WRAPPER}>
                <KpiCard
                    title={t('page.post_dated_checks.kpi.maturing_7')}
                    icon={CalendarClock}
                    iconColor="text-muted-foreground"
                    formattedValue={String(query.data.maturing)}
                >
                    <p className="mt-1 text-xs text-muted-foreground">
                        {t('page.post_dated_checks.kpi.maturing_7_hint')}
                    </p>
                </KpiCard>
            </div>
            <div className={KPI_CARD_WRAPPER}>
                <KpiCard
                    title={t('page.post_dated_checks.kpi.bounced')}
                    icon={AlertTriangle}
                    iconColor="text-muted-foreground"
                    formattedValue={String(query.data.bounced)}
                    valueClassName={
                        query.data.bounced > 0
                            ? 'text-destructive-foreground'
                            : undefined
                    }
                >
                    <p className="mt-1 text-xs text-muted-foreground">
                        {t('page.post_dated_checks.kpi.bounced_hint')}
                    </p>
                </KpiCard>
            </div>
        </div>
    );
}
