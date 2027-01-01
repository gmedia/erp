import {
    formatChangePercentage,
    getChangePercentageTextClass,
    getChangeTextClass,
} from '@/components/reports/financial/FinancialReportSection';
import {
    adjustmentSignPrefix,
    isNegativeDecimalString,
    type Psak118MpmMeasure,
} from '@/components/reports/financial/psak118-mpm';
import { Psak118MpmManagerDialog } from '@/components/reports/financial/Psak118MpmManagerDialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import { cn, formatCurrency } from '@/lib/utils';
import { ChevronDown, ChevronRight, Settings2 } from 'lucide-react';
import { useState } from 'react';

interface Psak118MpmSectionProps {
    readonly measures: readonly Psak118MpmMeasure[];
    readonly showComparison: boolean;
    readonly fiscalYearId?: number;
}

function MpmAmountCell({
    value,
    emphasis = false,
    muted = false,
}: Readonly<{ value: string; emphasis?: boolean; muted?: boolean }>) {
    return (
        <TableCell
            className={cn(
                'text-right whitespace-nowrap tabular-nums',
                emphasis && 'font-semibold',
                muted && 'text-muted-foreground',
                isNegativeDecimalString(value) && 'text-destructive-foreground',
            )}
        >
            {formatCurrency(value)}
        </TableCell>
    );
}

function MpmComparisonCells({
    comparison,
    change,
    percentage,
    emphasis = false,
}: Readonly<{
    comparison: string;
    change: string;
    percentage: number;
    emphasis?: boolean;
}>) {
    const numericChange = Number.parseFloat(change) || 0;
    const numericComparison = Number.parseFloat(comparison) || 0;

    return (
        <>
            <MpmAmountCell value={comparison} emphasis={emphasis} muted />
            <TableCell
                className={cn(
                    'text-right whitespace-nowrap tabular-nums',
                    emphasis && 'font-semibold',
                    getChangeTextClass(numericChange),
                )}
            >
                {formatCurrency(change)}
            </TableCell>
            <TableCell
                className={cn(
                    'text-right whitespace-nowrap tabular-nums',
                    emphasis && 'font-semibold',
                    getChangePercentageTextClass(percentage, numericComparison),
                )}
            >
                {formatChangePercentage(percentage, numericComparison)}
            </TableCell>
        </>
    );
}

export function Psak118MpmSection({
    measures,
    showComparison,
    fiscalYearId,
}: Psak118MpmSectionProps) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const canManage = can('management_performance_measure');
    const [open, setOpen] = useState(true);
    const [managerOpen, setManagerOpen] = useState(false);

    if (measures.length === 0 && !canManage) {
        return null;
    }

    if (measures.length === 0) {
        return (
            <>
                <div className="flex justify-end">
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={() => setManagerOpen(true)}
                        data-testid="psak118-mpm-manage-button"
                    >
                        <Settings2 className="size-4" />
                        {t('psak118.mpm.manage_button')}
                    </Button>
                </div>
                <Psak118MpmManagerDialog
                    open={managerOpen}
                    onOpenChange={setManagerOpen}
                    fiscalYearId={fiscalYearId}
                />
            </>
        );
    }

    return (
        <>
            <Card className="min-w-0" data-testid="psak118-mpm-section">
                <Collapsible open={open} onOpenChange={setOpen}>
                    <CardHeader className="max-md:px-3">
                        <div className="flex flex-col gap-3 md:flex-row md:items-start md:justify-between">
                            <div className="min-w-0 space-y-1">
                                <CollapsibleTrigger asChild>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        className="h-auto justify-start gap-1.5 p-0 text-left hover:bg-transparent"
                                    >
                                        {open ? (
                                            <ChevronDown className="size-4 shrink-0 text-muted-foreground" />
                                        ) : (
                                            <ChevronRight className="size-4 shrink-0 text-muted-foreground" />
                                        )}
                                        <CardTitle className="text-base font-semibold">
                                            {t('psak118.mpm.section_title')}
                                        </CardTitle>
                                    </Button>
                                </CollapsibleTrigger>
                                <CardDescription>
                                    {t('psak118.mpm.section_description')}
                                </CardDescription>
                            </div>
                            {canManage && (
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    className="shrink-0"
                                    onClick={() => setManagerOpen(true)}
                                    data-testid="psak118-mpm-manage-button"
                                >
                                    <Settings2 className="size-4" />
                                    {t('psak118.mpm.manage_button')}
                                </Button>
                            )}
                        </div>
                    </CardHeader>
                    <CollapsibleContent>
                        <CardContent className="grid gap-4 max-md:px-3">
                            <p className="text-xs text-muted-foreground">
                                {t('psak118.mpm.sign_note')}
                            </p>
                            {measures.map((measure) => (
                                <div
                                    key={measure.ulid}
                                    className="overflow-hidden rounded-lg border border-border bg-background"
                                    data-testid={`psak118-mpm-${measure.code}`}
                                >
                                    <div className="flex flex-wrap items-baseline justify-between gap-2 border-b border-border bg-muted/40 px-3 py-2.5">
                                        <div className="min-w-0 space-y-0.5">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <Badge
                                                    variant="outline"
                                                    className="font-mono text-xs"
                                                >
                                                    {measure.code}
                                                </Badge>
                                                <span className="text-sm font-semibold text-foreground">
                                                    {measure.name}
                                                </span>
                                            </div>
                                            {measure.description && (
                                                <p className="text-xs text-muted-foreground">
                                                    {measure.description}
                                                </p>
                                            )}
                                        </div>
                                        <span className="font-mono text-sm font-bold whitespace-nowrap tabular-nums">
                                            {formatCurrency(measure.mpm_amount)}
                                        </span>
                                    </div>
                                    <div className="overflow-x-auto">
                                        <Table>
                                            <TableHeader>
                                                <TableRow>
                                                    <TableHead className="w-28">
                                                        {t('column.code')}
                                                    </TableHead>
                                                    <TableHead>
                                                        {t(
                                                            'reports.financial.column.account',
                                                        )}
                                                    </TableHead>
                                                    <TableHead className="text-right whitespace-nowrap">
                                                        {t(
                                                            'reports.financial.column.current',
                                                        )}
                                                    </TableHead>
                                                    {showComparison && (
                                                        <>
                                                            <TableHead className="text-right whitespace-nowrap">
                                                                {t(
                                                                    'reports.financial.column.comparison',
                                                                )}
                                                            </TableHead>
                                                            <TableHead className="text-right whitespace-nowrap">
                                                                {t(
                                                                    'reports.financial.column.change',
                                                                )}
                                                            </TableHead>
                                                            <TableHead className="text-right whitespace-nowrap">
                                                                {t(
                                                                    'reports.financial.column.percentage',
                                                                )}
                                                            </TableHead>
                                                        </>
                                                    )}
                                                </TableRow>
                                            </TableHeader>
                                            <TableBody>
                                                <TableRow className="bg-card font-medium">
                                                    <TableCell />
                                                    <TableCell>
                                                        {t(
                                                            `psak118.subtotal.${measure.base_subtotal}`,
                                                        )}
                                                    </TableCell>
                                                    <MpmAmountCell
                                                        value={
                                                            measure.base_amount
                                                        }
                                                        emphasis
                                                    />
                                                    {showComparison && (
                                                        <MpmComparisonCells
                                                            comparison={
                                                                measure.comparison_base_amount
                                                            }
                                                            change={
                                                                measure.change_base_amount
                                                            }
                                                            percentage={
                                                                measure.change_percentage_base_amount
                                                            }
                                                            emphasis
                                                        />
                                                    )}
                                                </TableRow>
                                                {measure.adjustments.map(
                                                    (adjustment, idx) => (
                                                        <TableRow
                                                            key={`${measure.ulid}-adj-${idx}`}
                                                        >
                                                            <TableCell className="font-mono text-xs text-muted-foreground">
                                                                {adjustment.account_codes.join(
                                                                    ', ',
                                                                )}
                                                            </TableCell>
                                                            <TableCell className="pl-6">
                                                                <span className="mr-1.5 font-mono text-muted-foreground">
                                                                    {adjustmentSignPrefix(
                                                                        adjustment.sign,
                                                                    )}
                                                                </span>
                                                                {
                                                                    adjustment.label
                                                                }
                                                            </TableCell>
                                                            <MpmAmountCell
                                                                value={
                                                                    adjustment.signed_amount
                                                                }
                                                            />
                                                            {showComparison && (
                                                                <MpmComparisonCells
                                                                    comparison={
                                                                        adjustment.comparison_signed_amount
                                                                    }
                                                                    change={
                                                                        adjustment.change_signed_amount
                                                                    }
                                                                    percentage={
                                                                        adjustment.change_percentage_signed_amount
                                                                    }
                                                                />
                                                            )}
                                                        </TableRow>
                                                    ),
                                                )}
                                                <TableRow className="border-t border-border font-medium">
                                                    <TableCell />
                                                    <TableCell>
                                                        {t(
                                                            'psak118.mpm.total_adjustments',
                                                        )}
                                                    </TableCell>
                                                    <MpmAmountCell
                                                        value={
                                                            measure.adjustments_total
                                                        }
                                                        emphasis
                                                    />
                                                    {showComparison && (
                                                        <MpmComparisonCells
                                                            comparison={
                                                                measure.comparison_adjustments_total
                                                            }
                                                            change={
                                                                measure.change_adjustments_total
                                                            }
                                                            percentage={
                                                                measure.change_percentage_adjustments_total
                                                            }
                                                            emphasis
                                                        />
                                                    )}
                                                </TableRow>
                                                <TableRow className="border-t border-border bg-muted/50 font-semibold">
                                                    <TableCell className="font-mono text-xs">
                                                        {measure.code}
                                                    </TableCell>
                                                    <TableCell>
                                                        {measure.name}
                                                    </TableCell>
                                                    <MpmAmountCell
                                                        value={
                                                            measure.mpm_amount
                                                        }
                                                        emphasis
                                                    />
                                                    {showComparison && (
                                                        <MpmComparisonCells
                                                            comparison={
                                                                measure.comparison_mpm_amount
                                                            }
                                                            change={
                                                                measure.change_mpm_amount
                                                            }
                                                            percentage={
                                                                measure.change_percentage_mpm_amount
                                                            }
                                                            emphasis
                                                        />
                                                    )}
                                                </TableRow>
                                            </TableBody>
                                        </Table>
                                    </div>
                                </div>
                            ))}
                        </CardContent>
                    </CollapsibleContent>
                </Collapsible>
            </Card>
            {canManage && (
                <Psak118MpmManagerDialog
                    open={managerOpen}
                    onOpenChange={setManagerOpen}
                    fiscalYearId={fiscalYearId}
                />
            )}
        </>
    );
}
