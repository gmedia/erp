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

const CODE_CLASS = 'md:w-[76px] md:min-w-[76px]';
const NAME_CLASS = 'md:w-[200px] md:min-w-[200px]';
const AMOUNT_CLASS = 'w-[150px] min-w-[150px] md:w-[150px] md:min-w-[150px]';
const IDENTITY_CLASS = 'w-[136px] min-w-[136px] md:w-[300px] md:min-w-[300px]';
const NUMERIC_CLASS = 'px-3 text-right tabular-nums whitespace-nowrap';
const IDENTITY_STICKY =
    'max-md:sticky max-md:left-0 max-md:z-20 max-md:bg-background';

const ROW_CLASS: Record<StatementRow['kind'], string> = {
    section: 'bg-muted/40 font-semibold',
    account: '',
    subtotal: 'font-semibold border-t',
    total: 'bg-muted/50 font-bold border-t-2',
};

const EMPHASIS_CLASS: Record<NonNullable<StatementRow['emphasis']>, string> = {
    cta: 'text-info',
    nci: 'text-warning',
};

interface StatementAmountCellsProps {
    row: StatementRow;
    entities: ConsolidationReport['entities'];
    formatAmount: (value: bigint) => string;
}

function StatementAmountCells({
    row,
    entities,
    formatAmount,
}: Readonly<StatementAmountCellsProps>) {
    if (row.kind === 'section') {
        return <TableCell colSpan={entities.length + 2} className="p-0" />;
    }

    const emphasisClass = row.emphasis && EMPHASIS_CLASS[row.emphasis];

    return (
        <>
            {row.cells.map((cell, index) => (
                <TableCell
                    key={entities[index]?.company_id ?? index}
                    className={cn(AMOUNT_CLASS, NUMERIC_CLASS)}
                >
                    {formatAmount(cell)}
                </TableCell>
            ))}
            <TableCell className={cn(AMOUNT_CLASS, NUMERIC_CLASS)}>
                {formatAmount(row.elimination)}
            </TableCell>
            <TableCell
                className={cn(
                    AMOUNT_CLASS,
                    NUMERIC_CLASS,
                    'font-semibold',
                    emphasisClass,
                )}
                data-testid={`consolidation-total-${row.code ?? row.key}`}
            >
                {formatAmount(row.total)}
            </TableCell>
        </>
    );
}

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
                        <div
                            key={key}
                            className="rounded-lg bg-muted/40 px-3 py-2"
                        >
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
                    <col className={IDENTITY_CLASS} />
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
                                IDENTITY_CLASS,
                                IDENTITY_STICKY,
                                'max-md:z-30',
                            )}
                            data-sticky-column="identity"
                        >
                            <div className="flex min-w-0 flex-col gap-0.5 md:flex-row md:items-center md:gap-2">
                                <span
                                    className={cn(
                                        CODE_CLASS,
                                        'hidden shrink-0 md:inline',
                                    )}
                                >
                                    {t('page.consolidation_reports.col_code')}
                                </span>
                                <span className={cn(NAME_CLASS, 'min-w-0')}>
                                    {t(
                                        'page.consolidation_reports.col_account',
                                    )}
                                </span>
                            </div>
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
                                        IDENTITY_CLASS,
                                        IDENTITY_STICKY,
                                        'break-words whitespace-normal',
                                        row.emphasis &&
                                            EMPHASIS_CLASS[row.emphasis],
                                    )}
                                    data-sticky-column="identity"
                                >
                                    <div className="flex min-w-0 flex-col gap-0.5 md:flex-row md:items-baseline md:gap-2">
                                        <span
                                            className={cn(
                                                CODE_CLASS,
                                                'font-mono text-xs text-muted-foreground md:shrink-0',
                                            )}
                                        >
                                            {row.code ?? ''}
                                        </span>
                                        <span
                                            className={cn(
                                                NAME_CLASS,
                                                'min-w-0',
                                            )}
                                        >
                                            {label(row)}
                                        </span>
                                    </div>
                                </TableCell>
                                <StatementAmountCells
                                    row={row}
                                    entities={report.entities}
                                    formatAmount={formatAmount}
                                />
                            </TableRow>
                        );
                    })}
                </TableBody>
            </Table>
        </div>
    );
}
