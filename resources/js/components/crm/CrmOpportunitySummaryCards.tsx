'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { formatCurrency, formatNumber } from '@/utils/formatters';

import { crmWinRate } from './crm-helpers';

export type CrmOpportunitySummary = {
    stages: {
        stage: string;
        count: number;
        total_expected_amount: string;
        weighted_expected_amount: string;
    }[];
    totals: {
        open_count: number;
        open_expected_amount: string;
        open_weighted_amount: string;
        won_count: number;
        won_amount: string;
        lost_count: number;
    };
};

type CrmOpportunitySummaryCardsProps = {
    summary: CrmOpportunitySummary | undefined;
};

export function CrmOpportunitySummaryCards({
    summary,
}: Readonly<CrmOpportunitySummaryCardsProps>) {
    const totals = summary?.totals;
    const winRate = crmWinRate(totals?.won_count ?? 0, totals?.lost_count ?? 0);

    const cards = [
        {
            key: 'open',
            title: {
                key: 'page.crm_opportunities.summary_open',
                fallback: 'Open Opportunities',
            },
            value: formatNumber(totals?.open_count ?? 0),
        },
        {
            key: 'pipeline',
            title: {
                key: 'page.crm_opportunities.summary_pipeline',
                fallback: 'Open Pipeline Value',
            },
            value: formatCurrency(totals?.open_expected_amount ?? 0),
        },
        {
            key: 'weighted',
            title: {
                key: 'page.crm_opportunities.summary_weighted',
                fallback: 'Weighted Value',
            },
            value: formatCurrency(totals?.open_weighted_amount ?? 0),
        },
        {
            key: 'win_rate',
            title: {
                key: 'page.crm_opportunities.summary_win_rate',
                fallback: 'Win Rate',
            },
            value: `${formatNumber(winRate)}%`,
        },
    ];

    return (
        <div className="grid w-full min-w-0 grid-cols-2 gap-3 lg:grid-cols-4">
            {cards.map((card) => (
                <Card key={card.key} className="gap-2 py-4">
                    <CardHeader className="px-4">
                        <CardTitle className="text-sm font-medium text-muted-foreground">
                            <LabelText label={card.title} />
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="px-4">
                        <p className="text-lg font-semibold tabular-nums">
                            {card.value}
                        </p>
                    </CardContent>
                </Card>
            ))}
        </div>
    );
}
