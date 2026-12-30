import { HelpHint } from '@/components/common/HelpHint';
import { ComputedSectionsCard } from '@/components/reports/financial/ComputedSectionsCard';
import { FinancialReportExportButton } from '@/components/reports/financial/FinancialReportExportButton';
import {
    FinancialReportHeaderMeta,
    FinancialReportPageShell,
    useComparisonFinancialReportPage,
} from '@/components/reports/financial/FinancialReportPageShell';
import {
    FinancialReportSection,
    formatChangePercentage,
    getChangeTextClass,
    type ReportAccountNode,
} from '@/components/reports/financial/FinancialReportSection';
import {
    FinancialStatusBadge,
    FinancialSummaryCard,
} from '@/components/reports/financial/FinancialSummaryCard';
import {
    Psak118Statement,
    type Psak118Report,
} from '@/components/reports/financial/Psak118Statement';
import { Separator } from '@/components/ui/separator';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/i18n-context';
import { useExport } from '@/hooks/useExport';
import { cn, formatCurrency } from '@/lib/utils';

interface StandardReport {
    revenues: ReportAccountNode[];
    expenses: ReportAccountNode[];
    totals: {
        revenue: number;
        expense: number;
        net_income: number;
        comparison_revenue?: number;
        comparison_expense?: number;
        comparison_net_income?: number;
        change_revenue?: number;
        change_percentage_revenue?: number;
        change_expense?: number;
        change_percentage_expense?: number;
        change_net_income?: number;
        change_percentage_net_income?: number;
    };
}

const emptyStandardReport: StandardReport = {
    revenues: [],
    expenses: [],
    totals: { revenue: 0, expense: 0, net_income: 0 },
};

const emptyPsak118Report: Psak118Report = { sections: [], totals: {} };

const STANDARD = 'standard';
const PSAK118 = 'psak118';

export default function IncomeStatement() {
    const { t } = useTranslation();
    const {
        fiscalYears,
        selectedYearId,
        comparisonYearId,
        branchId,
        departmentId,
        presentation,
        report: loadedReport,
        computedSections,
        selectedFiscalYear,
        selectedComparisonFiscalYear,
        handleYearChange,
        handleComparisonChange,
        handleBranchChange,
        handleDepartmentChange,
        handlePresentationChange,
        isLoading,
        error,
    } = useComparisonFinancialReportPage<StandardReport | Psak118Report>({
        queryKey: 'income-statement',
        endpoint: 'income-statement',
        emptyReport: emptyStandardReport,
    });

    const isPsak118 = presentation === PSAK118;
    const psak118Report =
        'sections' in loadedReport ? loadedReport : emptyPsak118Report;
    const report =
        'sections' in loadedReport ? emptyStandardReport : loadedReport;

    const { exporting, exportData } = useExport({
        endpoint: '/api/reports/income-statement/export',
    });

    const totalRevenue = report.totals?.revenue || 0;
    const totalExpense = report.totals?.expense || 0;
    const netIncome = report.totals?.net_income || 0;
    const netIncomeComparison = report.totals?.comparison_net_income || 0;
    const netIncomeChange = report.totals?.change_net_income || 0;
    const netIncomeChangePct = report.totals?.change_percentage_net_income || 0;
    const isProfit =
        (isPsak118 ? (psak118Report.totals.net_profit ?? 0) : netIncome) >= 0;

    return (
        <FinancialReportPageShell
            title="Income Statement"
            titleKey="menu.income_statement_report"
            descriptionKey="page.income_statement.description"
            path="/reports/income-statement"
            fiscalYears={fiscalYears}
            selectedYearId={selectedYearId}
            comparisonYearId={comparisonYearId}
            onYearChange={handleYearChange}
            onComparisonChange={(value) =>
                handleComparisonChange(value, selectedYearId)
            }
            branchId={branchId}
            onBranchChange={(value) =>
                handleBranchChange(value, selectedYearId)
            }
            departmentId={departmentId}
            onDepartmentChange={(value) =>
                handleDepartmentChange(value, selectedYearId)
            }
            isLoading={isLoading}
            hasError={!!error}
            headerMeta={
                <FinancialReportHeaderMeta
                    fiscalYear={selectedFiscalYear}
                    comparisonFiscalYear={selectedComparisonFiscalYear}
                    showComparisonBadge
                >
                    <FinancialStatusBadge
                        isPositive={isProfit}
                        positiveLabel={t('reports.financial.status.profit')}
                        negativeLabel={t('reports.financial.status.loss')}
                    />
                </FinancialReportHeaderMeta>
            }
            headerActions={
                <FinancialReportExportButton
                    exporting={exporting}
                    selectedYearId={selectedYearId}
                    comparisonYearId={comparisonYearId}
                    branchId={branchId}
                    departmentId={departmentId}
                    onExport={(payload) =>
                        void exportData({
                            ...payload,
                            ...(isPsak118 && { presentation: PSAK118 }),
                        })
                    }
                />
            }
        >
            <Tabs
                value={isPsak118 ? PSAK118 : STANDARD}
                onValueChange={(value) =>
                    handlePresentationChange(value === STANDARD ? '' : value)
                }
                className="min-w-0 gap-3"
            >
                <TabsList aria-label={t('psak118.presentation.label')}>
                    <TabsTrigger value={STANDARD}>
                        {t('psak118.presentation.standard')}
                    </TabsTrigger>
                    <TabsTrigger value={PSAK118}>
                        {t('psak118.presentation.psak118')}
                    </TabsTrigger>
                </TabsList>
                <TabsContent value={PSAK118} className="min-w-0">
                    <Psak118Statement
                        report={psak118Report}
                        showComparison={!!comparisonYearId}
                    />
                </TabsContent>
                <TabsContent value={STANDARD} className="min-w-0">
                    <div className="grid min-w-0 gap-6 max-md:gap-4">
                        <FinancialReportSection
                            title="Revenue"
                            titleKey="reports.financial.section.revenue"
                            nodes={report.revenues || []}
                            total={report.totals?.revenue || 0}
                            comparisonTotal={report.totals?.comparison_revenue}
                            change={report.totals?.change_revenue}
                            changePercentage={
                                report.totals?.change_percentage_revenue
                            }
                            showComparison={!!comparisonYearId}
                        />

                        <FinancialReportSection
                            title="Expense"
                            titleKey="reports.financial.section.expense"
                            nodes={report.expenses || []}
                            total={report.totals?.expense || 0}
                            comparisonTotal={report.totals?.comparison_expense}
                            change={report.totals?.change_expense}
                            changePercentage={
                                report.totals?.change_percentage_expense
                            }
                            showComparison={!!comparisonYearId}
                        />

                        <FinancialSummaryCard
                            description={t(
                                'reports.financial.income_statement.description',
                            )}
                            status={
                                <FinancialStatusBadge
                                    isPositive={isProfit}
                                    positiveLabel={t(
                                        'reports.financial.status.profit',
                                    )}
                                    negativeLabel={t(
                                        'reports.financial.status.loss',
                                    )}
                                />
                            }
                        >
                            <div className="grid gap-3 rounded-lg bg-background p-4 max-md:p-3">
                                <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
                                    <span className="min-w-0 flex-1 text-sm break-words text-muted-foreground">
                                        {t(
                                            'reports.financial.income_statement.total_revenue',
                                        )}
                                    </span>
                                    <span className="ml-auto shrink-0 text-right text-sm font-semibold whitespace-nowrap tabular-nums">
                                        {formatCurrency(totalRevenue)}
                                    </span>
                                </div>
                                <Separator />
                                <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
                                    <span className="min-w-0 flex-1 text-sm break-words text-muted-foreground">
                                        {t(
                                            'reports.financial.income_statement.total_expense',
                                        )}
                                    </span>
                                    <span className="ml-auto shrink-0 text-right text-sm font-semibold whitespace-nowrap tabular-nums">
                                        {formatCurrency(totalExpense)}
                                    </span>
                                </div>
                                <Separator />
                                <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
                                    <span className="inline-flex min-w-0 flex-1 flex-wrap items-center gap-1 text-sm break-words text-muted-foreground">
                                        {t(
                                            'reports.financial.income_statement.net_income',
                                        )}
                                        <HelpHint term="report.income_statement_net_income" />
                                    </span>
                                    <span
                                        className={cn(
                                            'ml-auto shrink-0 text-right text-sm font-semibold whitespace-nowrap tabular-nums',
                                            isProfit
                                                ? 'text-success'
                                                : 'text-destructive-foreground',
                                        )}
                                    >
                                        {formatCurrency(netIncome)}
                                    </span>
                                </div>
                                {!!comparisonYearId && (
                                    <>
                                        <Separator />
                                        <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
                                            <span className="min-w-0 flex-1 text-sm break-words text-muted-foreground">
                                                {t(
                                                    'reports.financial.income_statement.net_income_comparison',
                                                )}
                                            </span>
                                            <span className="ml-auto shrink-0 text-right text-sm font-semibold whitespace-nowrap text-muted-foreground tabular-nums">
                                                {formatCurrency(
                                                    netIncomeComparison,
                                                )}
                                            </span>
                                        </div>
                                        <Separator />
                                        <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
                                            <span className="min-w-0 flex-1 text-sm break-words text-muted-foreground">
                                                {t(
                                                    'reports.financial.income_statement.net_income_change',
                                                )}
                                            </span>
                                            <span
                                                className={cn(
                                                    'ml-auto flex shrink-0 flex-wrap justify-end gap-x-1.5 text-right text-sm font-semibold tabular-nums',
                                                    getChangeTextClass(
                                                        netIncomeChange,
                                                    ),
                                                )}
                                            >
                                                <span className="whitespace-nowrap">
                                                    {formatCurrency(
                                                        netIncomeChange,
                                                    )}
                                                </span>
                                                <span className="whitespace-nowrap">
                                                    (
                                                    {formatChangePercentage(
                                                        netIncomeChangePct,
                                                        netIncomeComparison,
                                                    )}
                                                    )
                                                </span>
                                            </span>
                                        </div>
                                    </>
                                )}
                            </div>
                        </FinancialSummaryCard>

                        <ComputedSectionsCard
                            sections={computedSections}
                            title="Income Summary"
                            titleKey="reports.financial.income_statement.summary"
                        />
                    </div>
                </TabsContent>
            </Tabs>
        </FinancialReportPageShell>
    );
}
