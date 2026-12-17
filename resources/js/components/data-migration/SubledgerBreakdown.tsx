'use client';

import { Button } from '@/components/ui/button';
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
import { cn } from '@/lib/utils';
import type { CutoverDryRunReport } from '@/types/data-migration';
import { ChevronDown } from 'lucide-react';
import { useState } from 'react';
import { formatAmount, isZeroDecimal } from './data-migration-math';

const NUMERIC = 'text-right tabular-nums';

export function SubledgerBreakdown({
    report,
}: Readonly<{ report: CutoverDryRunReport }>) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    const diversion = report.clearing_39900_summary;
    const tieOut = report.branch_tie_out;

    if (diversion.length === 0 && tieOut.length === 0) {
        return null;
    }

    return (
        <Collapsible open={open} onOpenChange={setOpen}>
            <CollapsibleTrigger asChild>
                <Button
                    variant="secondary"
                    size="sm"
                    data-testid="toggle-subledger-breakdown"
                >
                    {t('data_migration.ui.report.breakdown')}
                    <ChevronDown
                        className={cn(
                            'transition-transform',
                            open && 'rotate-180',
                        )}
                    />
                </Button>
            </CollapsibleTrigger>
            <CollapsibleContent className="mt-3 space-y-4">
                <div className="rounded-xl bg-card">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>
                                    {t(
                                        'data_migration.ui.report.column_branch',
                                    )}
                                </TableHead>
                                {(
                                    [
                                        'gl_dr',
                                        'gl_cr',
                                        'ar_cr',
                                        'ap_dr',
                                        'stock_cr',
                                        'asset_cr',
                                    ] as const
                                ).map((key) => (
                                    <TableHead key={key} className="text-right">
                                        {t(
                                            `data_migration.ui.report.diversion.${key}`,
                                        )}
                                    </TableHead>
                                ))}
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {diversion.map((row) => (
                                <TableRow key={row.branch_id}>
                                    <TableCell className="font-medium">
                                        {row.branch_name}
                                    </TableCell>
                                    <TableCell className={NUMERIC}>
                                        {formatAmount(row.gl_diverted_debit)}
                                    </TableCell>
                                    <TableCell className={NUMERIC}>
                                        {formatAmount(row.gl_diverted_credit)}
                                    </TableCell>
                                    <TableCell className={NUMERIC}>
                                        {formatAmount(row.subledger_ar_credit)}
                                    </TableCell>
                                    <TableCell className={NUMERIC}>
                                        {formatAmount(row.subledger_ap_debit)}
                                    </TableCell>
                                    <TableCell className={NUMERIC}>
                                        {formatAmount(
                                            row.subledger_inventory_credit,
                                        )}
                                    </TableCell>
                                    <TableCell className={NUMERIC}>
                                        {formatAmount(
                                            row.subledger_assets_credit,
                                        )}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>

                <div className="rounded-xl bg-card">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>
                                    {t(
                                        'data_migration.ui.report.column_branch',
                                    )}
                                </TableHead>
                                {(['ar', 'ap', 'stock', 'asset'] as const).map(
                                    (key) => (
                                        <TableHead
                                            key={key}
                                            className="text-right"
                                        >
                                            {t(
                                                `data_migration.ui.report.variance.${key}`,
                                            )}
                                        </TableHead>
                                    ),
                                )}
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {tieOut.map((row) => {
                                const variances = [
                                    row.gl_ar_vs_open_ar_variance,
                                    row.gl_ap_vs_open_ap_variance,
                                    row.gl_inventory_vs_stock_variance,
                                    row.gl_fixed_asset_nbv_vs_register_variance,
                                ];

                                return (
                                    <TableRow key={row.branch_id}>
                                        <TableCell className="font-medium">
                                            {row.branch_name}
                                        </TableCell>
                                        {variances.map((value, index) => (
                                            <TableCell
                                                key={index}
                                                className={cn(
                                                    NUMERIC,
                                                    !isZeroDecimal(value) &&
                                                        'text-destructive-foreground',
                                                )}
                                            >
                                                {formatAmount(value)}
                                            </TableCell>
                                        ))}
                                    </TableRow>
                                );
                            })}
                        </TableBody>
                    </Table>
                </div>
            </CollapsibleContent>
        </Collapsible>
    );
}
