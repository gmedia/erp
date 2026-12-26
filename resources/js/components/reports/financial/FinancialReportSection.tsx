import { HelpHint } from '@/components/common/HelpHint';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useTranslation } from '@/contexts/i18n-context';
import { useIsMobile } from '@/hooks/use-mobile';
import { cn, formatCurrency } from '@/lib/utils';
import { formatNumber } from '@/utils/formatters';
import { ChevronDown, ChevronRight } from 'lucide-react';
import { useState } from 'react';
import { translateOr } from './FinancialReportPageShell';

export interface ReportAccountNode {
    id: number | string;
    code: string;
    name: string;
    balance: number;
    comparison_balance?: number;
    change?: number;
    change_percentage?: number;
    children?: ReportAccountNode[];
    level: number;
}

export type FinancialReportMetric =
    | 'assets'
    | 'liabilities'
    | 'equity'
    | 'revenues'
    | 'expenses'
    | 'revenue'
    | 'expense';

type FinancialReportTotals = Partial<
    Record<FinancialReportMetric, number> &
        Record<`comparison_${FinancialReportMetric}`, number> &
        Record<`change_${FinancialReportMetric}`, number> &
        Record<`change_percentage_${FinancialReportMetric}`, number>
>;

type FinancialReportSectionConfig = {
    title: string;
    titleKey: string;
    metric: FinancialReportMetric;
    hintKey?: string;
};

type FinancialReportSectionGroupReport = Partial<
    Record<FinancialReportMetric, ReportAccountNode[]>
>;

export const financialPositionSectionConfigs: readonly FinancialReportSectionConfig[] =
    [
        {
            title: 'Assets',
            titleKey: 'reports.financial.section.assets',
            metric: 'assets',
        },
        {
            title: 'Liabilities',
            titleKey: 'reports.financial.section.liabilities',
            metric: 'liabilities',
            hintKey: 'report.balance_sheet_liabilities',
        },
        {
            title: 'Equity',
            titleKey: 'reports.financial.section.equity',
            metric: 'equity',
        },
    ];

export const getChangeTextClass = (
    value: number,
    metric: FinancialReportMetric = 'assets',
): string => {
    if (value < 0) {
        return 'text-destructive-foreground';
    }

    if (value > 0) {
        return metric === 'liabilities' || metric === 'equity'
            ? 'text-foreground'
            : 'text-success';
    }

    return 'text-muted-foreground';
};

export const getSignedAmountTextClass = (value: number): string => {
    if (value < 0) {
        return 'text-destructive-foreground';
    }

    return '';
};

/**
 * Format persentase perubahan; pembanding 0 menghasilkan `—` (n/a) alih-alih
 * `0.0%` yang menyesatkan (W4-21).
 */
export const getChangePercentageTextClass = (
    percentage: number | null | undefined,
    comparisonBase: number | null | undefined,
): string => {
    if (
        comparisonBase === null ||
        comparisonBase === undefined ||
        comparisonBase === 0
    ) {
        return 'text-muted-foreground';
    }

    return getChangeTextClass(percentage ?? 0);
};

export const formatChangePercentage = (
    percentage: number | null | undefined,
    comparisonBase: number | null | undefined,
): string => {
    if (
        comparisonBase === null ||
        comparisonBase === undefined ||
        comparisonBase === 0
    ) {
        return '—';
    }

    return `${formatNumber(percentage ?? 0, {
        minimumFractionDigits: 1,
        maximumFractionDigits: 1,
    })}%`;
};

const ACCOUNT_COLUMN_CLASS = 'w-48 shrink-0 sm:w-64 md:w-96';
const NUMERIC_GROUP_CLASS =
    'ml-auto flex shrink-0 items-center gap-2 text-right tabular-nums sm:gap-3 md:gap-4';
const AMOUNT_COLUMN_CLASS =
    'w-32 shrink-0 px-1 text-right whitespace-nowrap tabular-nums md:w-36';
const PERCENT_COLUMN_CLASS =
    'w-16 shrink-0 px-1 text-right whitespace-nowrap tabular-nums md:w-20';

function AccountRow({
    node,
    depth = 0,
    isExpanded = true,
    showComparison = false,
    metric = 'assets',
    compactIndent = false,
}: Readonly<{
    node: ReportAccountNode;
    depth?: number;
    isExpanded?: boolean;
    showComparison?: boolean;
    metric?: FinancialReportMetric;
    compactIndent?: boolean;
}>) {
    const [expanded, setExpanded] = useState(isExpanded);
    const isMobile = useIsMobile();
    const hasChildren = node.children && node.children.length > 0;
    const changeValue = node.change || 0;
    const changeTextClass = getChangeTextClass(changeValue, metric);
    const indentRem = isMobile
        ? Math.min(depth * 0.5, compactIndent ? 1 : 1.25)
        : depth * 1.5;
    const expandIcon = expanded ? (
        <ChevronDown className="h-4 w-4 shrink-0 text-muted-foreground" />
    ) : (
        <ChevronRight className="h-4 w-4 shrink-0 text-muted-foreground" />
    );

    return (
        <>
            <div
                data-testid="financial-account-row"
                className={cn(
                    'flex w-max min-w-full items-stretch border-b border-border/40 bg-background text-sm hover:bg-muted/40',
                    hasChildren && 'bg-card font-semibold',
                )}
            >
                <div
                    className={cn(
                        'sticky left-0 z-10 flex items-stretch self-stretch border-r border-border bg-background px-2',
                        ACCOUNT_COLUMN_CLASS,
                    )}
                >
                    <Button
                        type="button"
                        variant="ghost"
                        className={cn(
                            'h-auto w-full min-w-0 flex-1 items-center justify-start gap-1.5 self-center rounded-md px-0 py-1.5 text-left text-sm whitespace-normal hover:bg-transparent max-md:min-h-11',
                            hasChildren ? 'font-semibold' : 'font-normal',
                        )}
                        aria-expanded={hasChildren ? expanded : undefined}
                        onClick={() => hasChildren && setExpanded(!expanded)}
                        style={{
                            paddingLeft: `${indentRem}rem`,
                        }}
                    >
                        {hasChildren ? (
                            expandIcon
                        ) : (
                            <div className="w-4 shrink-0" aria-hidden />
                        )}
                        <span className="flex min-w-0 flex-1 flex-col gap-0.5 md:flex-row md:items-baseline md:gap-2">
                            <span className="shrink-0 font-mono text-xs leading-tight whitespace-nowrap text-muted-foreground">
                                {node.code}
                            </span>
                            <span className="min-w-0 flex-1 leading-snug break-words">
                                {node.name}
                            </span>
                        </span>
                    </Button>
                </div>
                <div className={NUMERIC_GROUP_CLASS}>
                    <div
                        className={cn(
                            AMOUNT_COLUMN_CLASS,
                            getSignedAmountTextClass(node.balance),
                        )}
                    >
                        {formatCurrency(node.balance)}
                    </div>
                    {showComparison && (
                        <>
                            <div
                                className={cn(
                                    AMOUNT_COLUMN_CLASS,
                                    'text-muted-foreground',
                                    getSignedAmountTextClass(
                                        node.comparison_balance || 0,
                                    ),
                                )}
                            >
                                {formatCurrency(node.comparison_balance || 0)}
                            </div>
                            <div
                                className={cn(
                                    AMOUNT_COLUMN_CLASS,
                                    changeTextClass,
                                )}
                            >
                                {formatCurrency(changeValue)}
                            </div>
                            <div
                                className={cn(
                                    PERCENT_COLUMN_CLASS,
                                    getChangePercentageTextClass(
                                        node.change_percentage,
                                        node.comparison_balance,
                                    ),
                                )}
                            >
                                {formatChangePercentage(
                                    node.change_percentage,
                                    node.comparison_balance,
                                )}
                            </div>
                        </>
                    )}
                </div>
            </div>
            {hasChildren &&
                expanded &&
                node.children!.map((child) => (
                    <AccountRow
                        key={child.id}
                        node={child}
                        depth={depth + 1}
                        showComparison={showComparison}
                        metric={metric}
                        compactIndent={compactIndent}
                    />
                ))}
        </>
    );
}

export function FinancialReportSection({
    title,
    titleKey,
    hintKey,
    nodes,
    total,
    comparisonTotal,
    change,
    changePercentage,
    showComparison,
    metric = 'assets',
    compactIndent = false,
}: Readonly<{
    title: string;
    titleKey?: string;
    hintKey?: string;
    nodes: ReportAccountNode[];
    total: number;
    comparisonTotal?: number;
    change?: number;
    changePercentage?: number;
    showComparison?: boolean;
    metric?: FinancialReportMetric;
    compactIndent?: boolean;
}>) {
    const { t } = useTranslation();
    const [expandAll, setExpandAll] = useState(true);
    const [expandKey, setExpandKey] = useState(0);
    const changeValue = change || 0;
    const changeTextClass = getChangeTextClass(changeValue, metric);
    const sectionTitle = titleKey ? translateOr(t, titleKey, title) : title;

    const setExpanded = (value: Readonly<boolean>) => {
        setExpandAll(value);
        setExpandKey((k) => k + 1);
    };

    return (
        <Card className="min-w-0 max-md:gap-4 max-md:py-4">
            <CardHeader className="pb-2 max-md:px-3">
                <div className="flex flex-col gap-3 md:flex-row md:items-center md:justify-between">
                    <div className="flex flex-wrap items-center gap-2">
                        <CardTitle className="flex items-center gap-1.5 text-base font-semibold">
                            {sectionTitle}
                            {hintKey ? <HelpHint term={hintKey} /> : null}
                        </CardTitle>
                        <div className="flex flex-wrap items-center gap-2">
                            <Button
                                size="sm"
                                variant="outline"
                                className="h-9 max-md:min-h-11 md:h-8"
                                onClick={() => setExpanded(true)}
                                disabled={expandAll}
                            >
                                {t('reports.financial.expand_all')}
                            </Button>
                            <Button
                                size="sm"
                                variant="outline"
                                className="h-9 max-md:min-h-11 md:h-8"
                                onClick={() => setExpanded(false)}
                                disabled={!expandAll}
                            >
                                {t('reports.financial.collapse_all')}
                            </Button>
                        </div>
                    </div>
                    <div className="grid w-full min-w-0 grid-cols-2 gap-x-3 gap-y-1 text-right tabular-nums md:flex md:w-auto md:flex-nowrap md:items-center md:justify-end md:gap-4">
                        <span
                            className={cn(
                                'min-w-0 text-sm font-bold whitespace-nowrap max-md:overflow-x-auto md:w-36 md:shrink-0',
                                getSignedAmountTextClass(total),
                            )}
                        >
                            {formatCurrency(total)}
                        </span>
                        {showComparison && (
                            <>
                                <span
                                    className={cn(
                                        'min-w-0 text-sm font-bold whitespace-nowrap text-muted-foreground max-md:overflow-x-auto md:w-36 md:shrink-0',
                                        getSignedAmountTextClass(
                                            comparisonTotal || 0,
                                        ),
                                    )}
                                >
                                    {formatCurrency(comparisonTotal || 0)}
                                </span>
                                <span
                                    className={cn(
                                        'min-w-0 text-sm font-bold whitespace-nowrap max-md:overflow-x-auto md:w-36 md:shrink-0',
                                        changeTextClass,
                                    )}
                                >
                                    {formatCurrency(changeValue)}
                                </span>
                                <span
                                    className={cn(
                                        'min-w-0 text-sm font-bold whitespace-nowrap max-md:overflow-x-auto md:w-20 md:shrink-0',
                                        getChangePercentageTextClass(
                                            changePercentage,
                                            comparisonTotal,
                                        ),
                                    )}
                                >
                                    {formatChangePercentage(
                                        changePercentage,
                                        comparisonTotal,
                                    )}
                                </span>
                            </>
                        )}
                    </div>
                </div>
            </CardHeader>
            <CardContent className="max-md:px-3">
                {nodes.length === 0 ? (
                    <div className="py-4 text-center text-muted-foreground italic">
                        {t('reports.financial.no_accounts')}
                    </div>
                ) : (
                    <div className="overflow-hidden rounded-lg bg-background">
                        <div
                            className="max-h-[60dvh] w-full min-w-0 overflow-auto"
                            data-testid="financial-section-scroller"
                        >
                            <div className="w-max min-w-full">
                                <div
                                    className="sticky top-0 z-20 flex w-max min-w-full items-stretch border-b border-border bg-background text-xs font-medium text-muted-foreground"
                                    data-testid="financial-section-header"
                                >
                                    <div
                                        className={cn(
                                            'sticky left-0 z-30 flex items-center gap-2 border-r border-border bg-background px-2 py-2',
                                            ACCOUNT_COLUMN_CLASS,
                                        )}
                                    >
                                        <div
                                            className="w-4 shrink-0"
                                            aria-hidden
                                        />
                                        <span className="min-w-0 flex-1 whitespace-nowrap">
                                            {t(
                                                'reports.financial.column.account',
                                            )}
                                        </span>
                                    </div>
                                    <div className={NUMERIC_GROUP_CLASS}>
                                        <div className={AMOUNT_COLUMN_CLASS}>
                                            {t(
                                                'reports.financial.column.current',
                                            )}
                                        </div>
                                        {showComparison && (
                                            <>
                                                <div
                                                    className={
                                                        AMOUNT_COLUMN_CLASS
                                                    }
                                                >
                                                    {t(
                                                        'reports.financial.column.comparison',
                                                    )}
                                                </div>
                                                <div
                                                    className={
                                                        AMOUNT_COLUMN_CLASS
                                                    }
                                                >
                                                    {t(
                                                        'reports.financial.column.change',
                                                    )}
                                                </div>
                                                <div
                                                    className={
                                                        PERCENT_COLUMN_CLASS
                                                    }
                                                >
                                                    {t(
                                                        'reports.financial.column.percentage',
                                                    )}
                                                </div>
                                            </>
                                        )}
                                    </div>
                                </div>
                                {nodes.map((node) => (
                                    <AccountRow
                                        key={`${expandKey}-${node.id}`}
                                        node={node}
                                        showComparison={showComparison}
                                        metric={metric}
                                        compactIndent={compactIndent}
                                    />
                                ))}
                            </div>
                        </div>
                    </div>
                )}
            </CardContent>
        </Card>
    );
}

export function ComparisonFinancialReportSection({
    title,
    titleKey,
    hintKey,
    metric,
    nodes,
    totals,
    showComparison = false,
    compactIndent = false,
}: Readonly<{
    title: string;
    titleKey?: string;
    hintKey?: string;
    metric: FinancialReportMetric;
    nodes: ReportAccountNode[];
    totals: FinancialReportTotals;
    showComparison?: boolean;
    compactIndent?: boolean;
}>) {
    return (
        <FinancialReportSection
            title={title}
            titleKey={titleKey}
            hintKey={hintKey}
            nodes={nodes}
            total={totals[metric] || 0}
            comparisonTotal={totals[`comparison_${metric}`]}
            change={totals[`change_${metric}`]}
            changePercentage={totals[`change_percentage_${metric}`]}
            showComparison={showComparison}
            metric={metric}
            compactIndent={compactIndent}
        />
    );
}

export function ComparisonFinancialReportSectionGroup({
    sections,
    report,
    totals,
    showComparison = false,
    className,
    compactIndent = false,
}: Readonly<{
    sections: readonly FinancialReportSectionConfig[];
    report: FinancialReportSectionGroupReport;
    totals: FinancialReportTotals;
    showComparison?: boolean;
    className?: string;
    compactIndent?: boolean;
}>) {
    const content = sections.map(({ title, titleKey, hintKey, metric }) => (
        <ComparisonFinancialReportSection
            key={metric}
            title={title}
            titleKey={titleKey}
            hintKey={hintKey}
            metric={metric}
            nodes={report[metric] || []}
            totals={totals}
            showComparison={showComparison}
            compactIndent={compactIndent}
        />
    ));

    if (!className) {
        return <>{content}</>;
    }

    return <div className={cn('min-w-0', className)}>{content}</div>;
}
