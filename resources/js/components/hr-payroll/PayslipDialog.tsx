'use client';

import { DocumentPdfActions } from '@/components/common/DocumentPdfActions';
import { MoneyRow } from '@/components/hr-payroll/PayrollMoney';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useAuth } from '@/contexts/auth-context';
import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { type PayslipLine, type PayslipResponse } from '@/types/hr-payroll';
import { useQuery } from '@tanstack/react-query';

interface PayslipDialogProps {
    runUlid: string;
    itemUlid: string;
    onClose: () => void;
}

const EARNING_CATEGORIES = ['earning', 'allowance'];

function linesOf(lines: PayslipLine[], categories: string[]): PayslipLine[] {
    return lines.filter((line) => categories.includes(line.category));
}

function LineGroup({
    title,
    lines,
}: Readonly<{ title: string; lines: PayslipLine[] }>) {
    if (lines.length === 0) {
        return null;
    }

    return (
        <section className="space-y-0.5">
            <h3 className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                {title}
            </h3>
            {lines.map((line) => (
                <MoneyRow
                    key={`${line.category}-${line.code}`}
                    label={line.name}
                    value={line.amount}
                />
            ))}
        </section>
    );
}

/**
 * Slip gaji di layar beserta PDF ber-kop perusahaan. Judul memakai nama perusahaan dari pengaturan
 * (bukan hardcode). Di PDF, identitas selalu tersamar walau layar ini menampilkannya penuh. Cetak
 * lewat menu browser tetap hanya memuat isi slip (area `data-print-area`).
 */
export function PayslipDialog({
    runUlid,
    itemUlid,
    onClose,
}: Readonly<PayslipDialogProps>) {
    const { t } = useTranslation();
    const { companyName } = useAuth();
    const prefix = 'page.hr_payroll_runs';

    const { data, isLoading, isError } = useQuery<PayslipResponse>({
        queryKey: ['payroll-runs', 'payslip', runUlid, itemUlid],
        queryFn: async () => {
            const response = await axios.get<PayslipResponse>(
                `/api/payroll-runs/${runUlid}/items/${itemUlid}/payslip`,
            );

            return response.data;
        },
    });

    const item = data?.data;
    const run = data?.run;
    const lines = item?.lines ?? [];

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent
                mobileFullscreen
                className="max-h-dvh overflow-y-auto sm:max-w-xl"
                closeLabel={t('common.close')}
                data-print-area="payslip"
            >
                <DialogHeader>
                    <DialogTitle>{t(`${prefix}.payslip_title`)}</DialogTitle>
                    <DialogDescription>
                        {companyName} ·{' '}
                        {run
                            ? `${String(run.period_month).padStart(2, '0')}/${run.period_year} · ${run.document_number}`
                            : ''}
                    </DialogDescription>
                </DialogHeader>

                {isError ? (
                    <p
                        role="alert"
                        className="py-6 text-sm text-destructive-foreground"
                    >
                        {t(`${prefix}.payslip_load_failed`)}
                    </p>
                ) : isLoading || !item ? (
                    <p className="py-6 text-sm text-muted-foreground">
                        {t('common.loading')}
                    </p>
                ) : (
                    <div className="space-y-3" data-testid="payslip-body">
                        <div className="grid gap-1 text-sm sm:grid-cols-2">
                            <div>
                                <span className="text-muted-foreground">
                                    {t('column.employee')}:{' '}
                                </span>
                                <span className="font-medium">
                                    {item.employee_name ?? '-'}
                                </span>
                            </div>
                            <div>
                                <span className="text-muted-foreground">
                                    PTKP:{' '}
                                </span>
                                {item.ptkp_status ?? '-'}
                            </div>
                            <div>
                                <span className="text-muted-foreground">
                                    NIK:{' '}
                                </span>
                                {item.nik ?? '-'}
                            </div>
                            <div>
                                <span className="text-muted-foreground">
                                    NPWP:{' '}
                                </span>
                                {item.npwp ?? '-'}
                            </div>
                            <div className="sm:col-span-2">
                                <span className="text-muted-foreground">
                                    {t(`${prefix}.bank_account`)}:{' '}
                                </span>
                                {item.bank_name ?? '-'}{' '}
                                {item.bank_account_number ?? ''}
                            </div>
                        </div>

                        <LineGroup
                            title={t(`${prefix}.slip_earnings`)}
                            lines={linesOf(lines, EARNING_CATEGORIES)}
                        />
                        <LineGroup
                            title={t(`${prefix}.slip_deductions`)}
                            lines={linesOf(lines, [
                                'deduction',
                                'tax',
                                'bpjs_employee',
                            ])}
                        />
                        <LineGroup
                            title={t(`${prefix}.slip_employer_bpjs`)}
                            lines={linesOf(lines, ['bpjs_employer'])}
                        />
                        <MoneyRow
                            label={t(`${prefix}.take_home_pay`)}
                            value={item.net_pay}
                            strong
                        />
                    </div>
                )}

                <div className="flex flex-wrap justify-end gap-2 print:hidden">
                    {item && run && (
                        <DocumentPdfActions
                            resource="payslips"
                            ulid={itemUlid}
                            endpoint={`/api/payroll-runs/${runUlid}/items/${itemUlid}/payslip/pdf`}
                            documentNumber={`${run.document_number}-${item.employee_name ?? itemUlid}`}
                        />
                    )}
                    <Button type="button" variant="outline" onClick={onClose}>
                        {t('common.close')}
                    </Button>
                </div>
            </DialogContent>
        </Dialog>
    );
}
