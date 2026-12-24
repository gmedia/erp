'use client';

import { DocumentPdfActions } from '@/components/common/DocumentPdfActions';
import { StatusBadgeLabel } from '@/components/common/StatusBadgeLabel';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { type EssPayslip, type EssPayslipLine } from '@/types/hr-ess';
import { formatCurrency, formatMonth } from '@/utils/formatters';
import { useQuery } from '@tanstack/react-query';
import { type ReactNode } from 'react';

interface EssPayslipSheetProps {
    ulid: string | null;
    onClose: () => void;
}

interface PayslipDetailResponse {
    data: EssPayslip;
    run: EssPayslip['run'];
}

/** Kategori baris slip → bagian rincian; BPJS pemberi kerja tidak dipotong dari karyawan. */
const SECTION_CATEGORIES = {
    earnings: ['earning', 'allowance'],
    deductions: ['deduction'],
    bpjs: ['bpjs_employee'],
    tax: ['tax'],
} as const;

/** Urutan tampil: gaji/penghasilan dulu, lalu tunjangan; urutan DB tidak dijamin. */
function linesFor(
    lines: EssPayslipLine[],
    categories: readonly string[],
): EssPayslipLine[] {
    return lines
        .filter((line) => categories.includes(line.category))
        .map((line, index) => ({ line, index }))
        .sort(
            (a, b) =>
                categories.indexOf(a.line.category) -
                    categories.indexOf(b.line.category) || a.index - b.index,
        )
        .map(({ line }) => line);
}

function Row({
    label,
    value,
    strong = false,
}: Readonly<{ label: ReactNode; value: ReactNode; strong?: boolean }>) {
    return (
        <div
            className={`flex items-start justify-between gap-3 py-1 text-sm ${
                strong
                    ? 'mt-1 rounded-md bg-muted/60 px-2 py-2 text-base font-semibold text-foreground'
                    : ''
            }`}
        >
            <dt
                className={`min-w-0 ${strong ? 'text-foreground' : 'text-muted-foreground'}`}
            >
                {label}
            </dt>
            <dd className="shrink-0 text-right tabular-nums">{value}</dd>
        </div>
    );
}

function Section({
    title,
    lines,
}: Readonly<{ title: string; lines: EssPayslipLine[] }>) {
    if (lines.length === 0) {
        return null;
    }

    return (
        <section className="grid gap-0.5 border-t pt-2">
            <h3 className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                {title}
            </h3>
            <dl>
                {lines.map((line) => (
                    <Row
                        key={`${line.code}-${line.name}`}
                        label={line.name}
                        value={formatCurrency(line.amount)}
                    />
                ))}
            </dl>
        </section>
    );
}

function PayslipBody({ payslip }: Readonly<{ payslip: EssPayslip }>) {
    const { t } = useTranslation();
    const lines = payslip.lines ?? [];
    const run = payslip.run;
    const period = run
        ? formatMonth(new Date(run.period_year, run.period_month - 1, 1))
        : '-';

    return (
        <div className="grid gap-3 px-4 pb-4" data-testid="ess-payslip-detail">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <p className="text-xs text-muted-foreground">
                        {t('page.hr_ess.col_period')}
                    </p>
                    <p className="font-semibold">{period}</p>
                </div>
                {run ? <StatusBadgeLabel status={run.status} /> : null}
            </div>

            <dl className="grid gap-0.5 rounded-md border bg-muted/30 p-3">
                <Row
                    label={t('page.hr_ess.slip_document')}
                    value={run?.document_number ?? '-'}
                />
                <Row
                    label={t('page.hr_ess.slip_nik')}
                    value={payslip.nik ?? '-'}
                />
                <Row
                    label={t('page.hr_ess.slip_npwp')}
                    value={payslip.npwp ?? '-'}
                />
                <Row
                    label={t('page.hr_ess.slip_bank')}
                    value={`${payslip.bank_name ?? '-'} ${payslip.bank_account_number ?? ''}`.trim()}
                />
                <Row
                    label={t('page.hr_ess.slip_ptkp')}
                    value={payslip.ptkp_status}
                />
            </dl>

            <Section
                title={t('page.hr_ess.slip_earnings')}
                lines={linesFor(lines, SECTION_CATEGORIES.earnings)}
            />
            <Section
                title={t('page.hr_ess.slip_deductions')}
                lines={linesFor(lines, SECTION_CATEGORIES.deductions)}
            />
            <Section
                title={t('page.hr_ess.slip_bpjs')}
                lines={linesFor(lines, SECTION_CATEGORIES.bpjs)}
            />
            <Section
                title={t('page.hr_ess.slip_tax')}
                lines={linesFor(lines, SECTION_CATEGORIES.tax)}
            />

            <dl className="grid gap-0.5 border-t pt-2">
                <Row
                    label={t('page.hr_ess.col_gross')}
                    value={formatCurrency(payslip.gross_income)}
                />
                <Row
                    label={t('page.hr_ess.slip_net_pay')}
                    value={formatCurrency(payslip.net_pay)}
                    strong
                />
            </dl>
        </div>
    );
}

/** Sheet detail slip gaji pribadi yang dapat diunduh dan dicetak sebagai PDF. Hanya data masked dari server (UU PDP). */
export function EssPayslipSheet({
    ulid,
    onClose,
}: Readonly<EssPayslipSheetProps>) {
    const { t } = useTranslation();
    const { data, isLoading, isError } = useQuery({
        queryKey: ['ess-payslip', ulid],
        enabled: ulid !== null,
        queryFn: async () => {
            const response = await axios.get<PayslipDetailResponse>(
                `/api/ess/payslips/${ulid}`,
            );
            return { ...response.data.data, run: response.data.run };
        },
    });

    return (
        <Sheet open={ulid !== null} onOpenChange={(open) => !open && onClose()}>
            <SheetContent
                side="right"
                className="w-full overflow-y-auto sm:max-w-md print:static print:h-auto print:max-w-none print:overflow-visible print:border-0 print:shadow-none"
            >
                <SheetHeader>
                    <SheetTitle>
                        {t('page.hr_ess.payslip_detail_title')}
                    </SheetTitle>
                    <SheetDescription>
                        {t('page.hr_ess.payslip_detail_description')}
                    </SheetDescription>
                </SheetHeader>
                {isLoading ? (
                    <div className="grid gap-2 px-4">
                        <Skeleton className="h-6 bg-muted" />
                        <Skeleton className="h-32 bg-muted" />
                    </div>
                ) : null}
                {isError ? (
                    <p className="px-4 text-sm text-destructive-foreground">
                        {t('page.hr_ess.payslip_load_failed')}
                    </p>
                ) : null}
                {data ? <PayslipBody payslip={data} /> : null}
                <div className="mt-auto px-4 pb-4 print:hidden">
                    {data ? (
                        <DocumentPdfActions
                            resource="payslips"
                            ulid={data.ulid}
                            endpoint={`/api/ess/payslips/${data.ulid}/pdf`}
                            documentNumber={data.run?.document_number}
                            className="[&_button]:h-11 [&_button]:flex-1"
                        />
                    ) : null}
                </div>
            </SheetContent>
        </Sheet>
    );
}
