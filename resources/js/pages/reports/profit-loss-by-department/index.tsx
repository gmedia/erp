import { FinancialReportExportActions } from '@/components/reports/financial/FinancialReportExportActions';
import {
    FinancialReportHeaderMeta,
    type FinancialReportFiscalYear,
} from '@/components/reports/financial/FinancialReportPageShell';
import { FinancialStatusBadge } from '@/components/reports/financial/FinancialSummaryCard';
import {
    SingleYearFinancialReportPageShell,
    useSingleYearFinancialReportPage,
} from '@/components/reports/financial/FinancialTableReportPage';
import { DepartmentColumnPicker } from '@/components/reports/profit-loss-by-department/DepartmentColumnPicker';
import { ProfitLossByDepartmentTable } from '@/components/reports/profit-loss-by-department/ProfitLossByDepartmentTable';
import { getSelectedDepartmentKeys } from '@/components/reports/profit-loss-by-department/selectedDepartmentKeys';
import type { ProfitLossByDepartmentReport } from '@/components/reports/profit-loss-by-department/types';
import { useTranslation } from '@/contexts/i18n-context';
import { useMemo, useState } from 'react';

interface ProfitLossByDepartmentResponse {
    fiscalYears: FinancialReportFiscalYear[];
    selectedYearId: number;
    report: ProfitLossByDepartmentReport;
}

const emptyProfitLossByDepartmentReport: ProfitLossByDepartmentReport = {
    departments: [],
    revenues: [],
    expenses: [],
    totals: {
        revenue: { by_department: {}, total: 0 },
        expense: { by_department: {}, total: 0 },
        net_income: { by_department: {}, total: 0 },
    },
};

export default function ProfitLossByDepartment() {
    const { t } = useTranslation();
    const [hiddenKeys, setHiddenKeys] = useState<string[]>([]);
    const {
        fiscalYears,
        selectedYearId,
        branchId,
        report,
        selectedFiscalYear,
        handleYearChange,
        handleBranchChange,
        isLoading,
        error,
    } = useSingleYearFinancialReportPage<
        ProfitLossByDepartmentResponse['report']
    >({
        queryKey: 'profit-loss-by-department',
        endpoint: 'profit-loss-by-department',
        emptyReport: emptyProfitLossByDepartmentReport,
    });

    const isProfit = report.totals.net_income.total >= 0;
    const hasData = report.departments.length > 0;
    const selectedDepartmentIds = useMemo(
        () => getSelectedDepartmentKeys(report.departments, hiddenKeys),
        [report.departments, hiddenKeys],
    );

    return (
        <SingleYearFinancialReportPageShell
            title="P&L by Department"
            titleKey="menu.profit_loss_by_department_report"
            descriptionKey="page.profit_loss_by_department.description"
            path="/reports/profit-loss-by-department"
            fiscalYears={fiscalYears}
            selectedYearId={selectedYearId}
            onYearChange={handleYearChange}
            branchId={branchId}
            onBranchChange={handleBranchChange}
            isLoading={isLoading}
            hasError={!!error}
            headerMeta={
                <FinancialReportHeaderMeta fiscalYear={selectedFiscalYear}>
                    {hasData && (
                        <FinancialStatusBadge
                            isPositive={isProfit}
                            positiveLabel={t('reports.financial.status.profit')}
                            negativeLabel={t('reports.financial.status.loss')}
                        />
                    )}
                </FinancialReportHeaderMeta>
            }
            headerActions={
                <>
                    <DepartmentColumnPicker
                        departments={report.departments}
                        hiddenKeys={hiddenKeys}
                        onHiddenKeysChange={setHiddenKeys}
                        className="max-md:hidden"
                    />
                    <FinancialReportExportActions
                        report="profit-loss-by-department"
                        selectedYearId={selectedYearId}
                        fiscalYearName={selectedFiscalYear?.name}
                        branchId={branchId}
                        departmentIds={selectedDepartmentIds}
                    />
                </>
            }
        >
            <ProfitLossByDepartmentTable
                departments={report.departments}
                revenues={report.revenues}
                expenses={report.expenses}
                totals={report.totals}
                hiddenKeys={hiddenKeys}
                onHiddenKeysChange={setHiddenKeys}
            />
        </SingleYearFinancialReportPageShell>
    );
}
