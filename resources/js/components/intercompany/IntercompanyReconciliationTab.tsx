'use client';

import { FilterDatePicker } from '@/components/common/FilterDatePicker';
import { LabelText } from '@/components/common/TranslatedText';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Skeleton } from '@/components/ui/skeleton';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTranslation } from '@/contexts/i18n-context';
import { toDateInputValue } from '@/utils/date-format';
import { FORMAT_LOCALE } from '@/utils/formatters';
import { formatNumberByRegionalSettings } from '@/utils/number-format';
import { useState } from 'react';
import { IntercompanyMatchBadge } from './IntercompanyBadges';
import { companyLabel, type ReconciliationPair } from './intercompany-helpers';
import { useIntercompanyReconciliation } from './useIntercompanyReconciliation';

const amount = (value: string) =>
    formatNumberByRegionalSettings(value, {
        locale: FORMAT_LOCALE,
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });

interface ComparisonRow {
    key: string;
    label: string;
    left: string;
    right: string;
    variance: string;
    status: 'matched' | 'mismatch';
}

function comparisonsOf(pair: ReconciliationPair): ComparisonRow[] {
    const rp = pair.receivable_payable;
    const re = pair.revenue_expense;
    return [
        {
            key: 'rp',
            label: `${rp.receivable_account_code} vs ${rp.payable_account_code}`,
            left: rp.receivable_balance,
            right: rp.payable_balance,
            variance: rp.variance,
            status: rp.status,
        },
        {
            key: 're',
            label: `${re.revenue_account_code} vs ${re.expense_account_code}`,
            left: re.revenue_balance,
            right: re.expense_balance,
            variance: re.variance,
            status: re.status,
        },
    ];
}

/**
 * Rekonsiliasi piutang/utang dan pendapatan/beban per pasangan entitas. Satu kartu per pasangan
 * agar tetap terbaca di ponsel; tabel di dalam kartu memakai scroll lokal (bukan halaman).
 */
export function IntercompanyReconciliationTab() {
    const { t } = useTranslation();
    const [asOf, setAsOf] = useState('');
    const [from, setFrom] = useState('');
    // Server menolak `date_from` > `as_of_date` (atau > hari ini bila `as_of_date` kosong) dengan 422;
    // jangan kirim request yang pasti gagal.
    const rangeInvalid =
        from !== '' && from > (asOf || toDateInputValue(new Date()));
    const query = useIntercompanyReconciliation(
        {
            as_of_date: asOf || undefined,
            date_from: from || undefined,
        },
        { enabled: !rangeInvalid },
    );

    return (
        <div className="flex flex-col gap-3" data-testid="reconciliation-tab">
            <div className="flex flex-wrap items-end gap-2">
                <FilterDatePicker
                    label={t('page.intercompany.reconciliation.date_from')}
                    placeholder={t(
                        'page.intercompany.reconciliation.date_from',
                    )}
                    value={from}
                    onChange={(event) => setFrom(event.target.value)}
                />
                <FilterDatePicker
                    label={t('page.intercompany.reconciliation.as_of_date')}
                    placeholder={t(
                        'page.intercompany.reconciliation.as_of_date',
                    )}
                    value={asOf}
                    onChange={(event) => setAsOf(event.target.value)}
                />
                <Button
                    variant="outline"
                    onClick={() => {
                        setAsOf('');
                        setFrom('');
                    }}
                >
                    {t('common.reset_filters')}
                </Button>
            </div>

            {rangeInvalid ? (
                <Card>
                    <CardContent
                        role="alert"
                        className="py-8 text-center text-sm text-destructive-foreground"
                        data-testid="reconciliation-range-error"
                    >
                        {t(
                            'page.intercompany.reconciliation.date_range_invalid',
                        )}
                    </CardContent>
                </Card>
            ) : query.isError ? (
                <Card>
                    <CardContent
                        role="alert"
                        className="py-8 text-center text-sm text-destructive-foreground"
                        data-testid="reconciliation-error"
                    >
                        {t('page.intercompany.reconciliation.load_error')}
                    </CardContent>
                </Card>
            ) : query.isLoading || !query.data ? (
                <Skeleton className="h-40 w-full" />
            ) : query.data.pairs.length === 0 ? (
                <Card>
                    <CardContent className="py-8 text-center text-sm text-muted-foreground">
                        {t('page.intercompany.reconciliation.empty')}
                    </CardContent>
                </Card>
            ) : (
                query.data.pairs.map((pair) => (
                    <Card
                        key={`${pair.source_company?.id}-${pair.target_company?.id}`}
                        data-testid="reconciliation-pair"
                    >
                        <CardContent className="flex flex-col gap-3 pt-4">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <div className="min-w-0 font-medium">
                                    {companyLabel(pair.source_company)} →{' '}
                                    {companyLabel(pair.target_company)}
                                    <span className="ml-2 text-xs font-normal text-muted-foreground">
                                        {t(
                                            'page.intercompany.reconciliation.transactions',
                                            {
                                                count: String(
                                                    pair.transactions_count,
                                                ),
                                            },
                                        )}
                                    </span>
                                </div>
                                <IntercompanyMatchBadge status={pair.status} />
                            </div>
                            <Table className="min-w-[38rem] table-fixed">
                                <TableHeader>
                                    <TableRow>
                                        <TableHead className="w-[9rem]">
                                            <LabelText
                                                label={{
                                                    key: 'page.intercompany.reconciliation.accounts',
                                                    fallback: 'Accounts',
                                                }}
                                            />
                                        </TableHead>
                                        <TableHead className="text-right">
                                            <LabelText
                                                label={{
                                                    key: 'page.intercompany.reconciliation.source_balance',
                                                    fallback: 'Source balance',
                                                }}
                                            />
                                        </TableHead>
                                        <TableHead className="text-right">
                                            <LabelText
                                                label={{
                                                    key: 'page.intercompany.reconciliation.target_balance',
                                                    fallback: 'Target balance',
                                                }}
                                            />
                                        </TableHead>
                                        <TableHead className="text-right">
                                            <LabelText
                                                label={{
                                                    key: 'page.intercompany.reconciliation.variance',
                                                    fallback: 'Variance',
                                                }}
                                            />
                                        </TableHead>
                                        <TableHead>
                                            <LabelText
                                                label={{
                                                    key: 'page.intercompany.column.status',
                                                    fallback: 'Status',
                                                }}
                                            />
                                        </TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {comparisonsOf(pair).map((row) => (
                                        <TableRow key={row.key}>
                                            <TableCell className="whitespace-nowrap tabular-nums">
                                                {row.label}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                {amount(row.left)}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                {amount(row.right)}
                                            </TableCell>
                                            <TableCell
                                                className={`text-right tabular-nums ${
                                                    row.status === 'mismatch'
                                                        ? 'font-semibold text-destructive-foreground'
                                                        : ''
                                                }`}
                                            >
                                                {amount(row.variance)}
                                            </TableCell>
                                            <TableCell>
                                                <IntercompanyMatchBadge
                                                    status={row.status}
                                                />
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </CardContent>
                    </Card>
                ))
            )}
        </div>
    );
}
