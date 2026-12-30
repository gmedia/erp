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

type FinancialReportTotalValues = Partial<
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

// Di ponsel kolom akun dibuat sempit agar satu kolom nilai penuh tetap terlihat
// pada layar 360px (kolom akun + kolom nilai harus muat di scroller).
const ACCOUNT_COLUMN_CLASS = 'w-40 shrink-0 sm:w-64 md:w-96';
const NUMERIC_GROUP_CLASS =
    'ml-auto flex shrink-0 items-center gap-2 text-right tabular-nums sm:gap-3 md:gap-4';
const AMOUNT_COLUMN_CLASS =
    'w-36 shrink-0 px-1 text-right whitespace-nowrap tabular-nums';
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
        ? Math.min(depth * 0.75, compactIndent ? 1.5 : 1.875)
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
                        'sticky left-0 z-10 flex items-stretch self-stretch px-1.5 md:px-2',
                        hasChildren ? 'bg-card' : 'bg-background',
                        ACCOUNT_COLUMN_CLASS,
                    )}
                >
                    <Button
                        type="button"
                        variant="ghost"
                        className={cn(
                            'h-auto w-full min-w-0 flex-1 items-center justify-start gap-1 self-center rounded-md px-0 py-1.5 text-left text-sm whitespace-normal hover:bg-transparent has-[>svg]:px-0 max-md:min-h-11 max-md:text-[13px] md:gap-1.5',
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
                        <span className="block min-w-0 flex-1 leading-snug md:flex md:items-baseline md:gap-2">
                            <span className="mr-1 font-mono text-[11px] whitespace-nowrap text-muted-foreground md:mr-0 md:shrink-0 md:text-xs">
                                {node.code}
                            </span>{' '}
                            <span className="break-words md:min-w-0 md:flex-1">
                                {node.name}
                            </span>
                        </span>
                    </Button>
                </div>
                <div className={cn(NUMERIC_GROUP_CLASS, 'max-md:text-[13px]')}>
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

function SectionTotal({
    label,
    value,
    className,
    valueClassName,
}: Readonly<{
    label: string;
    value: string;
    className: string;
    valueClassName?: string;
}>) {
    return (
        <div
            className={cn(
                'flex min-w-0 items-baseline justify-between gap-3 md:block md:shrink-0',
                className,
            )}
        >
            <dt className="shrink-0 text-xs font-medium text-muted-foreground md:sr-only">
                {`${label}:`}
            </dt>
            <dd className="min-w-0 text-right">
                <span
                    className={cn(
                        'block text-sm font-bold break-words md:whitespace-nowrap',
                        valueClassName,
                    )}
                >
                    {value}
                </span>
            </dd>
        </div>
    );
}

/** Angka total satu baris: nilai, pembanding, perubahan, dan persentasenya. */
export function FinancialReportTotals({
    total,
    comparisonTotal,
    change,
    changePercentage,
    showComparison,
    metric = 'assets',
}: Readonly<{
    total: number;
    comparisonTotal?: number;
    change?: number;
    changePercentage?: number;
    showComparison?: boolean;
    metric?: FinancialReportMetric;
}>) {
    const { t } = useTranslation();
    const changeValue = change || 0;
    const changeTextClass = getChangeTextClass(changeValue, metric);

    return (
        <dl className="grid w-full min-w-0 grid-cols-1 gap-y-1 tabular-nums max-md:rounded-lg max-md:bg-background max-md:px-3 max-md:py-2 md:flex md:w-auto md:flex-nowrap md:items-center md:justify-end md:gap-4">
            <SectionTotal
                label={
                    showComparison
                        ? t('reports.financial.column.current')
                        : t('column.total')
                }
                value={formatCurrency(total)}
                className="md:w-36"
                valueClassName={getSignedAmountTextClass(total)}
            />
            {showComparison && (
                <>
                    <SectionTotal
                        label={t('reports.financial.column.comparison')}
                        value={formatCurrency(comparisonTotal || 0)}
                        className="md:w-36"
                        valueClassName={cn(
                            'text-muted-foreground',
                            getSignedAmountTextClass(comparisonTotal || 0),
                        )}
                    />
                    <SectionTotal
                        label={t('reports.financial.column.change')}
                        value={formatCurrency(changeValue)}
                        className="md:w-36"
                        valueClassName={changeTextClass}
                    />
                    <SectionTotal
                        label={`${t('reports.financial.column.change')} ${t('reports.financial.column.percentage')}`}
                        value={formatChangePercentage(
                            changePercentage,
                            comparisonTotal,
                        )}
                        className="md:w-20"
                        valueClassName={getChangePercentageTextClass(
                            changePercentage,
                            comparisonTotal,
                        )}
                    />
                </>
            )}
        </dl>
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
    const sectionTitle = titleKey ? translateOr(t, titleKey, title) : title;

    const setExpanded = (value: Readonly<boolean>) => {
        setExpandAll(value);
        setExpandKey((k) => k + 1);
    };

    return (
        <Card className="min-w-0 max-md:gap-4 max-md:py-4">
            <CardHeader className="pb-2 max-md:px-3">
                <div className="flex flex-col gap-3 max-md:gap-2 md:flex-row md:items-center md:justify-between">
                    <div className="flex flex-wrap items-center justify-between gap-2 md:justify-start">
                        <CardTitle className="flex items-center gap-1.5 text-base font-semibold">
                            {sectionTitle}
                            {hintKey ? <HelpHint term={hintKey} /> : null}
                        </CardTitle>
                        <div className="flex items-center gap-1 md:gap-2">
                            <Button
                                size="sm"
                                variant="secondary"
                                className="max-md:h-11"
                                onClick={() => setExpanded(true)}
                                disabled={expandAll}
                            >
                                {t('reports.financial.expand_all')}
                            </Button>
                            <Button
                                size="sm"
                                variant="secondary"
                                className="max-md:h-11"
                                onClick={() => setExpanded(false)}
                                disabled={!expandAll}
                            >
                                {t('reports.financial.collapse_all')}
                            </Button>
                        </div>
                    </div>
                    <FinancialReportTotals
                        total={total}
                        comparisonTotal={comparisonTotal}
                        change={change}
                        changePercentage={changePercentage}
                        showComparison={showComparison}
                        metric={metric}
                    />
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
                                            'sticky left-0 z-30 flex items-center gap-1 bg-background px-1.5 py-2 md:gap-1.5 md:px-2',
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
    totals: FinancialReportTotalValues;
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
    totals: FinancialReportTotalValues;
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
