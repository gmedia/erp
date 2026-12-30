'use client';

import { memo, useState } from 'react';

import { PageBanner } from '@/components/common/PageBanner';
import { StatusActionDialog } from '@/components/common/StatusActionDialog';
import { StatusBadgeLabel } from '@/components/common/StatusBadgeLabel';
import { ViewField } from '@/components/common/ViewField';
import { ViewModalShell } from '@/components/common/ViewModalShell';
import { MoneyRow } from '@/components/hr-payroll/PayrollMoney';
import { PayrollRunItemsTable } from '@/components/hr-payroll/PayrollRunItemsTable';
import { PayrollRunLedgerDialog } from '@/components/hr-payroll/PayrollRunLedgerDialog';
import { PAYABLE_STATUSES } from '@/components/hr-payroll/payrollRunStatus';
import { PayslipDialog } from '@/components/hr-payroll/PayslipDialog';
import { useBankCsvDownload } from '@/components/hr-payroll/useBankCsvDownload';
import { usePayrollRunDetail } from '@/components/hr-payroll/usePayrollRunDetail';
import { usePayrollRunStatusConfirm } from '@/components/hr-payroll/usePayrollRunStatusConfirm';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import { formatDate } from '@/lib/utils';
import { type PayrollItem, type PayrollRun } from '@/types/hr-payroll';
import { Download } from 'lucide-react';

interface PayrollRunDetailDialogProps {
    runUlid: string;
    onClose: () => void;
}

function RunSummary({ run }: Readonly<{ run: PayrollRun }>) {
    const { t } = useTranslation();
    const prefix = 'page.hr_payroll_runs';

    return (
        <div className="grid gap-4 md:grid-cols-2">
            <div className="grid gap-3 sm:grid-cols-2">
                <ViewField
                    label={t('column.document_number')}
                    value={run.document_number}
                />
                <ViewField
                    label={t('column.status')}
                    value={<StatusBadgeLabel status={run.status} />}
                />
                <ViewField
                    label={t('column.branch')}
                    value={run.branch?.name ?? '-'}
                />
                <ViewField
                    label={t('column.period')}
                    value={`${t(`tax_period.month_${run.period_month}`)} ${run.period_year}`}
                />
                <ViewField
                    label={t('column.run_type')}
                    value={t(`form_fields.payroll_runs.type_${run.run_type}`)}
                />
                {run.run_type === 'thr' && (
                    <ViewField
                        label={t('hr.payroll_run_holiday_date')}
                        value={
                            run.holiday_date
                                ? formatDate(run.holiday_date)
                                : t('hr.payroll_run_holiday_date_empty')
                        }
                    />
                )}
                <ViewField
                    label={t('column.employee_count')}
                    value={String(run.employee_count)}
                />
                {run.notes && (
                    <ViewField
                        label={t('column.notes')}
                        value={run.notes}
                        className="sm:col-span-2"
                    />
                )}
            </div>
            <div className="rounded-lg border border-border p-3">
                <h3 className="mb-1 text-sm font-semibold">
                    {t(`${prefix}.totals`)}
                </h3>
                <MoneyRow
                    label={t(`${prefix}.total_gross`)}
                    value={run.total_gross}
                />
                <MoneyRow
                    label={t(`${prefix}.total_pph21`)}
                    value={run.total_tax_pph21}
                />
                <MoneyRow
                    label={t(`${prefix}.total_bpjs_employer`)}
                    value={run.total_bpjs_employer}
                />
                <MoneyRow
                    label={t(`${prefix}.total_bpjs_employee`)}
                    value={run.total_bpjs_employee}
                />
                <MoneyRow
                    label={t(`${prefix}.total_net`)}
                    value={run.total_net_pay}
                    strong
                />
            </div>
        </div>
    );
}

function PayrollRunDetailBody({
    run,
    onClose,
}: Readonly<{ run: PayrollRun; onClose: () => void }>) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const prefix = 'page.hr_payroll_runs';
    const [payslip, setPayslip] = useState<PayrollItem | null>(null);

    // Batalkan menutup detail (run tidak lagi dapat dikerjakan). Aksi lain menyegarkan
    // detail lewat invalidasi kunci `payroll-runs` oleh useEntityStatusAction.
    const status = usePayrollRunStatusConfirm(run, (action) => {
        if (action === 'cancel') onClose();
    });
    const bankCsv = useBankCsvDownload();

    const payable = PAYABLE_STATUSES.includes(run.status);
    const canExportBank = payable && can('hr_payroll.export_bank');

    return (
        <>
            <ViewModalShell
                open
                onClose={onClose}
                title={t(`${prefix}.detail_title`)}
                description={run.document_number}
                contentClassName="sm:max-w-4xl"
                footer={
                    <>
                        {status.actions.map(({ action, label }) => (
                            <Button
                                key={action}
                                type="button"
                                variant="outline"
                                onClick={() => status.select(action)}
                            >
                                {label}
                            </Button>
                        ))}
                        {canExportBank && (
                            <Button
                                type="button"
                                variant="outline"
                                disabled={bankCsv.isPending}
                                onClick={() => bankCsv.mutate(run)}
                            >
                                <Download className="size-4" />
                                {t(`${prefix}.download_bank_csv`)}
                            </Button>
                        )}
                    </>
                }
            >
                <div className="space-y-4">
                    <RunSummary run={run} />
                    <PageBanner
                        tone="info"
                        title={t(`${prefix}.coretax_review_title`)}
                    >
                        {t(`${prefix}.coretax_review_description`)}
                    </PageBanner>
                    <section className="space-y-2">
                        <h3 className="text-sm font-semibold">
                            {t(`${prefix}.items_title`)}
                        </h3>
                        <PayrollRunItemsTable
                            key={`${run.ulid}-${run.calculated_at ?? 'none'}`}
                            runUlid={run.ulid}
                            payslipAvailable={payable}
                            onOpenPayslip={setPayslip}
                        />
                    </section>
                </div>
            </ViewModalShell>

            {status.inputAction !== null && status.inputConfig && (
                <PayrollRunLedgerDialog
                    kind={status.inputAction === 'pay' ? 'pay' : 'reverse'}
                    title={status.inputConfig.title}
                    description={status.inputConfig.description}
                    submitLabel={status.inputConfig.confirmLabel}
                    isProcessing={status.processing}
                    onSubmit={status.submitInput}
                    onClose={status.cancelPending}
                />
            )}

            <StatusActionDialog
                config={status.config}
                processing={status.processing}
                processingLabel={status.processingLabel}
                onConfirm={() => void status.confirm()}
                onCancel={status.cancelPending}
            />

            {payslip && (
                <PayslipDialog
                    runUlid={run.ulid}
                    itemUlid={payslip.ulid}
                    onClose={() => setPayslip(null)}
                />
            )}
        </>
    );
}

function PayrollRunDetailContent({
    runUlid,
    onClose,
}: Readonly<PayrollRunDetailDialogProps>) {
    const { t } = useTranslation();
    const { data: run, isError } = usePayrollRunDetail(runUlid);

    if (!run) {
        return (
            <ViewModalShell
                open
                onClose={onClose}
                title={t('page.hr_payroll_runs.detail_title')}
                description=""
            >
                {isError ? (
                    <p
                        role="alert"
                        className="py-6 text-sm text-destructive-foreground"
                    >
                        {t('page.hr_payroll_runs.detail_load_failed')}
                    </p>
                ) : (
                    <p className="py-6 text-sm text-muted-foreground">
                        {t('common.loading')}
                    </p>
                )}
            </ViewModalShell>
        );
    }

    return <PayrollRunDetailBody run={run} onClose={onClose} />;
}

export const PayrollRunDetailDialog = memo<PayrollRunDetailDialogProps>(
    function PayrollRunDetailDialog(props) {
        return <PayrollRunDetailContent {...props} />;
    },
);
