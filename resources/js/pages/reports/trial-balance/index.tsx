import { PageBanner } from '@/components/common/PageBanner';
import { ComputedSectionsCard } from '@/components/reports/financial/ComputedSectionsCard';
import { FinancialReportExportButton } from '@/components/reports/financial/FinancialReportExportButton';
import {
    FinancialReportHeaderMeta,
    type FinancialReportFiscalYear,
} from '@/components/reports/financial/FinancialReportPageShell';
import { FinancialStatusBadge } from '@/components/reports/financial/FinancialSummaryCard';
import {
    SingleYearFinancialReportPageShell,
    useSingleYearFinancialReportPage,
    type FinancialTableRow,
} from '@/components/reports/financial/FinancialTableReportPage';
import {
    Table,
    TableBody,
    TableCell,
    TableFooter,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTranslation } from '@/contexts/i18n-context';
import { useExport } from '@/hooks/useExport';
import { accountTypeLabel } from '@/lib/account-labels';
import { formatCurrency } from '@/lib/utils';

interface AccountItem extends FinancialTableRow {
    id: number;
    code: string;
    name: string;
    type: string;
    level: number;
    parent_id: number | null;
    normal_balance: 'debit' | 'credit';
    debit: number;
    credit: number;
}

interface TrialBalanceResponse {
    fiscalYears: FinancialReportFiscalYear[];
    selectedYearId: number;
    report: AccountItem[];
}

const emptyTrialBalanceReport: TrialBalanceResponse['report'] = [];

const CELL_PADDING_CLASS = 'pl-1.5 pr-1.5 md:pl-2 md:pr-2';

const NAME_CELL_CLASS = [
    'min-w-[104px] break-normal whitespace-normal md:min-w-0',
    CELL_PADDING_CLASS,
].join(' ');

const AMOUNT_HEAD_CLASS = [
    'min-w-[80px] text-right text-xs whitespace-nowrap tabular-nums md:min-w-0 md:text-sm',
    CELL_PADDING_CLASS,
].join(' ');

const AMOUNT_CELL_CLASS = [
    'text-right text-xs whitespace-nowrap tabular-nums md:text-sm',
    CELL_PADDING_CLASS,
].join(' ');

const CODE_CELL_CLASS = [
    'font-mono text-xs text-muted-foreground',
    CELL_PADDING_CLASS,
].join(' ');

const TOTAL_CELL_CLASS = [
    'text-right text-xs font-semibold whitespace-nowrap tabular-nums md:text-sm',
    CELL_PADDING_CLASS,
].join(' ');

export default function TrialBalance() {
    const { t } = useTranslation();
    const {
        fiscalYears,
        selectedYearId,
        branchId,
        report,
        computedSections,
        selectedFiscalYear,
        handleYearChange,
        handleBranchChange,
        isLoading,
        error,
    } = useSingleYearFinancialReportPage<TrialBalanceResponse['report']>({
        queryKey: 'trial-balance',
        endpoint: 'trial-balance',
        emptyReport: emptyTrialBalanceReport,
    });

    const { exporting, exportData } = useExport({
        endpoint: '/api/reports/trial-balance/export',
    });

    const totalDebit = report.reduce((sum, item) => sum + (item.debit || 0), 0);
    const totalCredit = report.reduce(
        (sum, item) => sum + (item.credit || 0),
        0,
    );
    const difference = Math.abs(totalDebit - totalCredit);
    const isBalanced = Math.abs(totalDebit - totalCredit) < 0.01;

    return (
        <SingleYearFinancialReportPageShell
            title="Trial Balance"
            titleKey="menu.trial_balance_report"
            descriptionKey="page.trial_balance.description"
            path="/reports/trial-balance"
            fiscalYears={fiscalYears}
            selectedYearId={selectedYearId}
            onYearChange={handleYearChange}
            branchId={branchId}
            onBranchChange={handleBranchChange}
            isLoading={isLoading}
            hasError={!!error}
            headerMeta={
                <FinancialReportHeaderMeta fiscalYear={selectedFiscalYear}>
                    {report.length > 0 && (
                        <FinancialStatusBadge
                            isPositive={isBalanced}
                            positiveLabel={t(
                                'reports.financial.balance_sheet.balanced',
                            )}
                            negativeLabel={`${t(
                                'reports.financial.balance_sheet.unbalanced',
                            )} • ${formatCurrency(difference, 0)}`}
                        />
                    )}
                </FinancialReportHeaderMeta>
            }
            headerActions={
                <FinancialReportExportButton
                    exporting={exporting}
                    selectedYearId={selectedYearId}
                    branchId={branchId}
                    onExport={exportData}
                />
            }
        >
            <div className="flex flex-col gap-3">
                <div className="overflow-hidden rounded-xl bg-card">
                    <div className="overflow-x-auto">
                        <Table className="md:min-w-[760px]" edgeFade={false}>
                            <TableHeader className="[&_th]:text-muted-foreground">
                                <TableRow>
                                    <TableHead
                                        className={`w-[52px] md:w-[120px] ${CELL_PADDING_CLASS}`}
                                    >
                                        {t('column.code')}
                                    </TableHead>
                                    <TableHead className={NAME_CELL_CLASS}>
                                        {t('column.account_name')}
                                    </TableHead>
                                    <TableHead className="hidden w-[120px] md:table-cell">
                                        {t('column.type')}
                                    </TableHead>
                                    <TableHead className={AMOUNT_HEAD_CLASS}>
                                        {t('column.debit')}
                                    </TableHead>
                                    <TableHead className={AMOUNT_HEAD_CLASS}>
                                        {t('column.credit')}
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {report.length === 0 ? (
                                    <TableRow>
                                        <TableCell
                                            colSpan={5}
                                            className="h-24 text-center text-muted-foreground"
                                        >
                                            {t('table.no_data')}
                                        </TableCell>
                                    </TableRow>
                                ) : (
                                    report.map((item) => (
                                        <TableRow key={item.id}>
                                            <TableCell
                                                className={CODE_CELL_CLASS}
                                            >
                                                {item.code}
                                            </TableCell>
                                            <TableCell
                                                className={NAME_CELL_CLASS}
                                            >
                                                <div
                                                    className="break-normal"
                                                    style={{
                                                        paddingLeft: `${Math.max(0, item.level - 1) * 1.25}rem`,
                                                    }}
                                                >
                                                    {item.name}
                                                </div>
                                            </TableCell>
                                            <TableCell className="hidden text-muted-foreground capitalize md:table-cell">
                                                {accountTypeLabel(t, item.type)}
                                            </TableCell>
                                            <TableCell
                                                className={AMOUNT_CELL_CLASS}
                                            >
                                                {item.debit === 0
                                                    ? '-'
                                                    : formatCurrency(
                                                          item.debit,
                                                          0,
                                                      )}
                                            </TableCell>
                                            <TableCell
                                                className={AMOUNT_CELL_CLASS}
                                            >
                                                {item.credit === 0
                                                    ? '-'
                                                    : formatCurrency(
                                                          item.credit,
                                                          0,
                                                      )}
                                            </TableCell>
                                        </TableRow>
                                    ))
                                )}
                            </TableBody>
                            {report.length > 0 && (
                                <TableFooter>
                                    <TableRow>
                                        <TableCell
                                            colSpan={3}
                                            className="text-right font-semibold"
                                        >
                                            {t('column.total')}
                                        </TableCell>
                                        <TableCell
                                            className={`${TOTAL_CELL_CLASS} ${isBalanced ? '' : 'text-destructive-foreground'}`}
                                        >
                                            {formatCurrency(totalDebit, 0)}
                                        </TableCell>
                                        <TableCell
                                            className={`${TOTAL_CELL_CLASS} ${isBalanced ? '' : 'text-destructive-foreground'}`}
                                        >
                                            {formatCurrency(totalCredit, 0)}
                                        </TableCell>
                                    </TableRow>
                                </TableFooter>
                            )}
                        </Table>
                    </div>
                </div>
                {!isBalanced && report.length > 0 && (
                    <PageBanner
                        tone="destructive"
                        title={t('reports.financial.balance_sheet.unbalanced')}
                    >
                        {t('reports.financial.balance_sheet.difference')}:{' '}
                        <span className="font-medium tabular-nums">
                            {formatCurrency(difference, 0)}
                        </span>
                    </PageBanner>
                )}
            </div>

            <ComputedSectionsCard
                sections={computedSections}
                title="Trial Balance Summary"
            />
        </SingleYearFinancialReportPageShell>
    );
}
