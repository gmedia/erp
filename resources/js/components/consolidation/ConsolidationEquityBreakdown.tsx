import { Badge } from '@/components/ui/badge';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { useTranslation } from '@/contexts/i18n-context';
import {
    CTA_CODE,
    formatMoney,
    formatMoneyStrict,
    NCI_CODE,
    toCents,
} from '@/lib/consolidation-statements';
import type { ConsolidationReport } from '@/types/consolidation';

interface ConsolidationEquityBreakdownProps {
    report: ConsolidationReport;
}

function Metric({
    testId,
    label,
    value,
}: Readonly<{ testId: string; label: string; value: string }>) {
    return (
        <div className="flex min-w-0 items-center justify-between gap-4 rounded-lg border bg-background p-3">
            <span className="text-sm text-muted-foreground">{label}</span>
            <span
                data-testid={testId}
                className="text-sm font-semibold tabular-nums"
            >
                {value}
            </span>
        </div>
    );
}

/** Pengendali vs 34000 NCI, 33000 CTA, atribusi laba, dan indikator neraca seimbang. */
export function ConsolidationEquityBreakdown({
    report,
}: Readonly<ConsolidationEquityBreakdownProps>) {
    const { t } = useTranslation();
    const { summary, balance_sheet: sheet, income_statement: income } = report;
    const balanced = toCents(summary.balance_diff) === 0n;
    const p = (key: string) => t(`page.consolidation_reports.${key}`);

    return (
        <Card data-testid="consolidation-equity-breakdown">
            <CardHeader className="gap-1">
                <div className="flex flex-wrap items-center gap-2">
                    <CardTitle className="text-base">
                        {p('equity_breakdown_title')}
                    </CardTitle>
                    <Badge
                        variant={balanced ? 'success' : 'destructive-soft'}
                        data-testid="consolidation-balance-indicator"
                    >
                        {balanced
                            ? p('balanced')
                            : `${p('unbalanced')} • ${formatMoney(summary.balance_diff)}`}
                    </Badge>
                </div>
                <CardDescription>{p('balance_equation')}</CardDescription>
            </CardHeader>
            <CardContent className="grid gap-3 md:grid-cols-2">
                <Metric
                    testId="metric-total-assets"
                    label={p('metric_total_assets')}
                    value={formatMoneyStrict(sheet.total_assets)}
                />
                <Metric
                    testId="metric-total-liabilities"
                    label={p('metric_total_liabilities')}
                    value={formatMoneyStrict(sheet.total_liabilities)}
                />
                <Metric
                    testId="metric-controlling-equity"
                    label={p('metric_controlling_equity')}
                    value={formatMoneyStrict(sheet.controlling_equity)}
                />
                <Metric
                    testId="metric-nci-equity"
                    label={`${p('metric_nci_equity')} (${NCI_CODE})`}
                    value={formatMoneyStrict(
                        sheet.non_controlling_interest.balance,
                    )}
                />
                <Metric
                    testId="metric-cta"
                    label={`${p('metric_cta')} (${CTA_CODE})`}
                    value={formatMoneyStrict(summary.controlling_cta)}
                />
                <Metric
                    testId="metric-total-equity-nci"
                    label={p('metric_total_equity_nci')}
                    value={formatMoneyStrict(sheet.total_equity_and_nci)}
                />
                <Metric
                    testId="metric-net-income-owners"
                    label={p('metric_net_income_owners')}
                    value={formatMoneyStrict(
                        income.net_income_attributable_to_owners,
                    )}
                />
                <Metric
                    testId="metric-net-income-nci"
                    label={p('metric_net_income_nci')}
                    value={formatMoneyStrict(
                        income.net_income_attributable_to_nci,
                    )}
                />
            </CardContent>
        </Card>
    );
}
