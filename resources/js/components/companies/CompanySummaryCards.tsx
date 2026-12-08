'use client';

import { KpiCard } from '@/components/common/KpiCard';
import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { type Company } from '@/types/company';
import { useQuery } from '@tanstack/react-query';
import { Building2, CircleCheck, GitMerge, Network } from 'lucide-react';
import { COMPANIES_API, COMPANY_SUMMARY_QUERY_KEY } from './company-helpers';

/** Jumlah entitas grup kecil: satu fetch (maks. 100) cukup untuk ringkasan KPI. */
export function CompanySummaryCards() {
    const { t } = useTranslation();
    const { data = [], isError } = useQuery<Company[]>({
        queryKey: COMPANY_SUMMARY_QUERY_KEY,
        queryFn: async () => {
            const response = await axios.get(COMPANIES_API, {
                params: { per_page: 100 },
            });

            return (response.data?.data ?? []) as Company[];
        },
    });

    const active = data.filter((item) => item.is_active).length;
    const full = data.filter(
        (item) => item.is_active && item.consolidation_method === 'full',
    ).length;
    const groups = data.filter(
        (item) => (item.subsidiaries_count ?? 0) > 0,
    ).length;

    if (isError) {
        return (
            <p
                className="text-sm text-destructive-foreground"
                role="alert"
                data-testid="company-summary-error"
            >
                {t('page.companies.kpi_load_failed')}
            </p>
        );
    }

    return (
        <div
            className="grid grid-cols-2 gap-3 lg:grid-cols-4"
            data-testid="company-summary"
        >
            <KpiCard
                title={t('page.companies.kpi_total')}
                icon={Building2}
                iconColor="text-info"
                formattedValue={String(data.length)}
            />
            <KpiCard
                title={t('page.companies.kpi_active')}
                icon={CircleCheck}
                iconColor="text-success"
                formattedValue={String(active)}
            />
            <KpiCard
                title={t('page.companies.kpi_full')}
                icon={GitMerge}
                iconColor="text-warning"
                formattedValue={String(full)}
            />
            <KpiCard
                title={t('page.companies.kpi_groups')}
                icon={Network}
                iconColor="text-muted-foreground"
                formattedValue={String(groups)}
            />
        </div>
    );
}
