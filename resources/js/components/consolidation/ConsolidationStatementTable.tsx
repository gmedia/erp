import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTranslation } from '@/contexts/i18n-context';
import {
    buildStatementMatrix,
    formatCents,
    formatCentsStrict,
    formatMoneyStrict,
    fromCents,
    type StatementRow,
} from '@/lib/consolidation-statements';
import { cn } from '@/lib/utils';
import type {
    ConsolidationReport,
    ConsolidationStatementKey,
} from '@/types/consolidation';
import { useMemo } from 'react';

const CODE_CLASS = 'w-[72px] min-w-[72px] md:w-[88px] md:min-w-[88px]';
const NAME_CLASS = 'w-[168px] min-w-[168px] md:w-[240px] md:min-w-[240px]';
const AMOUNT_CLASS = 'w-[150px] min-w-[150px] md:w-[170px] md:min-w-[170px]';
const NUMERIC_CLASS = 'px-3 text-right tabular-nums whitespace-nowrap';
const CODE_STICKY =
    'max-md:sticky max-md:left-0 max-md:z-20 max-md:bg-background';
const NAME_STICKY =
    'max-md:sticky max-md:left-[72px] max-md:z-20 max-md:bg-background';

const ROW_CLASS: Record<StatementRow['kind'], string> = {
    section: 'bg-muted/40 font-semibold',
    account: 'odd:bg-muted/10',
    subtotal: 'font-semibold border-t',
    total: 'bg-muted/50 font-bold border-t-2',
};

const EMPHASIS_CLASS: Record<NonNullable<StatementRow['emphasis']>, string> = {
    cta: 'text-info',
    nci: 'text-warning',
};

interface ConsolidationStatementTableProps {
    report: ConsolidationReport;
    statement: ConsolidationStatementKey;
}

export function ConsolidationStatementTable({
    report,
    statement,
}: Readonly<ConsolidationStatementTableProps>) {
    const { t } = useTranslation();
    const matrix = useMemo(
        () => buildStatementMatrix(report, statement),
        [report, statement],
    );

    const label = (row: StatementRow): string =>
        row.labelKey
            ? t(`page.consolidation_reports.row_${row.labelKey}`)
            : row.name;

    const tbTotals =
        statement === 'trial_balance' ? matrix.trialBalanceTotals : undefined;
    const totals = tbTotals
        ? [
              {
                  key: 'total_debit',
                  testId: 'consolidation-tb-total-debit',
                  value: fromCents(tbTotals.debit),
              },
              {
                  key: 'total_credit',
                  testId: 'consolidation-tb-total-credit',
                  value: fromCents(tbTotals.credit),
              },
              {
                  key: 'balance_difference',
                  testId: 'consolidation-tb-balance-difference',
                  value: fromCents(tbTotals.debit - tbTotals.credit),
              },
          ]
        : null;

    const note =
        statement === 'trial_balance'
            ? t('page.consolidation_reports.tb_sign_note')
            : null;

    return (
        <div className="flex min-w-0 flex-col gap-2">
            {note ? (
                <p
                    className="text-xs text-muted-foreground"
                    data-testid="consolidation-tb-note"
                >
                    {note}
                </p>
            ) : null}
            {totals ? (
                <dl
                    className="grid gap-2 sm:grid-cols-3"
                    data-testid="consolidation-tb-totals"
                >
                    {totals.map(({ key, testId, value }) => (
                        <div key={key} className="rounded-lg border px-3 py-2">
                            <dt className="text-xs text-muted-foreground">
                                {t(`page.consolidation_reports.tb_${key}`)}
                            </dt>
                            <dd
                                className="text-sm font-semibold tabular-nums"
                                data-testid={testId}
                            >
                                {formatMoneyStrict(value)}
                            </dd>
                        </div>
                    ))}
                </dl>
            ) : null}
            <Table
                edgeFadeOnPhone
                data-testid={`consolidation-${statement}-table`}
                className="min-w-[760px] table-fixed md:min-w-[980px]"
            >
                <colgroup>
                    <col className={CODE_CLASS} />
                    <col className={NAME_CLASS} />
                    {report.entities.map((entity) => (
                        <col key={entity.company_id} className={AMOUNT_CLASS} />
                    ))}
                    <col className={AMOUNT_CLASS} />
                    <col className={AMOUNT_CLASS} />
                </colgroup>
                <TableHeader className="[&_th]:text-muted-foreground">
                    <TableRow>
                        <TableHead
                            className={cn(
                                CODE_CLASS,
                                CODE_STICKY,
                                'max-md:z-30',
                            )}
                        >
                            {t('page.consolidation_reports.col_code')}
                        </TableHead>
                        <TableHead
                            className={cn(
                                NAME_CLASS,
                                NAME_STICKY,
                                'max-md:z-30',
                            )}
                            data-sticky-column="identity"
                        >
                            {t('page.consolidation_reports.col_account')}
                        </TableHead>
                        {report.entities.map((entity) => (
                            <TableHead
                                key={entity.company_id}
                                className={cn(AMOUNT_CLASS, NUMERIC_CLASS)}
                                data-testid="consolidation-entity-column"
                            >
                                <div className="flex flex-col items-end">
                                    <span>
                                        {entity.company_code ??
                                            entity.company_name}
                                    </span>
                                    <span className="text-xs font-normal">
                                        {entity.functional_currency_code} →{' '}
                                        {entity.reporting_currency_code}
                                    </span>
                                </div>
                            </TableHead>
                        ))}
                        <TableHead className={cn(AMOUNT_CLASS, NUMERIC_CLASS)}>
                            {t('page.consolidation_reports.col_eliminations')}
                        </TableHead>
                        <TableHead className={cn(AMOUNT_CLASS, NUMERIC_CLASS)}>
                            {t('page.consolidation_reports.col_consolidated')}
                        </TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {matrix.rows.map((row) => {
                        // Baris Total Neraca Saldo selalu angka (0,00), bukan tanda pisah.
                        const formatAmount =
                            statement === 'trial_balance' &&
                            row.kind === 'total'
                                ? formatCentsStrict
                                : formatCents;

                        return (
                            <TableRow
                                key={row.key}
                                className={ROW_CLASS[row.kind]}
                                data-testid={`consolidation-row-${row.code ?? row.key}`}
                            >
                                <TableCell
                                    className={cn(
                                        CODE_CLASS,
                                        CODE_STICKY,
                                        'font-mono text-xs text-muted-foreground',
                                    )}
                                >
                                    {row.code ?? ''}
                                </TableCell>
                                <TableCell
                                    className={cn(
                                        NAME_CLASS,
                                        NAME_STICKY,
                                        'break-words whitespace-normal',
                                        row.emphasis &&
                                            EMPHASIS_CLASS[row.emphasis],
                                    )}
                                    data-sticky-column="identity"
                                >
                                    {label(row)}
                                </TableCell>
                                {row.kind === 'section' ? (
                                    <TableCell
                                        colSpan={report.entities.length + 2}
                                        className="p-0"
                                    />
                                ) : (
                                    <>
                                        {row.cells.map((cell, index) => (
                                            <TableCell
                                                key={
                                                    report.entities[index]
                                                        ?.company_id ?? index
                                                }
                                                className={cn(
                                                    AMOUNT_CLASS,
                                                    NUMERIC_CLASS,
                                                )}
                                            >
                                                {formatAmount(cell)}
                                            </TableCell>
                                        ))}
                                        <TableCell
                                            className={cn(
                                                AMOUNT_CLASS,
                                                NUMERIC_CLASS,
                                            )}
                                        >
                                            {formatAmount(row.elimination)}
                                        </TableCell>
                                        <TableCell
                                            className={cn(
                                                AMOUNT_CLASS,
                                                NUMERIC_CLASS,
                                                'font-semibold',
                                                row.emphasis &&
                                                    EMPHASIS_CLASS[
                                                        row.emphasis
                                                    ],
                                            )}
                                            data-testid={`consolidation-total-${row.code ?? row.key}`}
                                        >
                                            {formatAmount(row.total)}
                                        </TableCell>
                                    </>
                                )}
                            </TableRow>
                        );
                    })}
                </TableBody>
            </Table>
        </div>
    );
}
