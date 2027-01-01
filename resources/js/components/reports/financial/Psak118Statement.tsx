import {
    FinancialReportSection,
    FinancialReportTotals,
    type ReportAccountNode,
} from '@/components/reports/financial/FinancialReportSection';
import { Psak118MpmSection } from '@/components/reports/financial/Psak118MpmSection';
import type { Psak118MpmMeasure } from '@/components/reports/financial/psak118-mpm';
import { Card, CardContent } from '@/components/ui/card';
import { useTranslation } from '@/contexts/i18n-context';
import type { IncomeStatementCategory } from '@/types/account';

export interface Psak118Report {
    sections: {
        category: IncomeStatementCategory;
        subtotal: string;
        accounts: ReportAccountNode[];
    }[];
    totals: Record<string, number>;
}

const totalsOf = (totals: Psak118Report['totals'], key: string) => ({
    total: totals[key] ?? 0,
    comparisonTotal: totals[`comparison_${key}`],
    change: totals[`change_${key}`],
    changePercentage: totals[`change_percentage_${key}`],
});

/** Laba rugi PSAK 118: tiap kategori diikuti subtotal berjalannya. */
export function Psak118Statement({
    report,
    showComparison,
    measures = [],
    fiscalYearId,
}: Readonly<{
    report: Psak118Report;
    showComparison: boolean;
    measures?: readonly Psak118MpmMeasure[];
    fiscalYearId?: number;
}>) {
    const { t } = useTranslation();

    return (
        <div className="grid min-w-0 gap-4">
            <p className="text-sm text-muted-foreground">{t('psak118.note')}</p>
            {report.sections.map(({ category, subtotal, accounts }) => (
                <div key={category} className="grid min-w-0 gap-2">
                    <FinancialReportSection
                        title={t(`psak118.category.${category}`)}
                        nodes={accounts}
                        {...totalsOf(report.totals, category)}
                        showComparison={showComparison}
                    />
                    <Card
                        className="min-w-0 py-4"
                        data-testid={`psak118-subtotal-${subtotal}`}
                    >
                        <CardContent className="flex flex-col gap-2 max-md:px-3 md:flex-row md:items-center md:justify-between">
                            <span className="text-base font-semibold">
                                {t(`psak118.subtotal.${subtotal}`)}
                            </span>
                            <FinancialReportTotals
                                {...totalsOf(report.totals, subtotal)}
                                showComparison={showComparison}
                            />
                        </CardContent>
                    </Card>
                </div>
            ))}
            <Psak118MpmSection
                measures={measures}
                showComparison={showComparison}
                fiscalYearId={fiscalYearId}
            />
        </div>
    );
}
