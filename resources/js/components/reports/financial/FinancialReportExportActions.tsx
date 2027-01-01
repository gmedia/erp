import { FinancialReportExportButton } from '@/components/reports/financial/FinancialReportExportButton';
import { buildFinancialReportPdfFilters } from '@/components/reports/financial/financialReportPdfFilters';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import { usePdfDownload } from '@/hooks/useDocumentPdf';
import { useExport } from '@/hooks/useExport';
import axios from '@/lib/axios';
import { FileText, Loader2 } from 'lucide-react';

interface FinancialReportExportActionsProps {
    /** Segmen API laporan, mis. `balance-sheet`. */
    readonly report: string;
    readonly selectedYearId: number;
    readonly fiscalYearName?: string;
    readonly comparisonYearId?: number;
    readonly branchId?: string | null;
    readonly departmentId?: string | null;
    readonly departmentIds?: readonly string[];
    readonly presentation?: string;
}

/** Ekspor Excel dan unduh PDF; keduanya selalu mengirim filter yang sama. */
export function FinancialReportExportActions({
    report,
    selectedYearId,
    fiscalYearName,
    comparisonYearId,
    branchId,
    departmentId,
    departmentIds,
    presentation,
}: FinancialReportExportActionsProps) {
    const { t } = useTranslation();
    const endpoint = `/api/reports/${report}/export`;
    const { exporting, exportData } = useExport({ endpoint });
    const filters = buildFinancialReportPdfFilters({
        selectedYearId,
        comparisonYearId,
        branchId,
        departmentId,
        departmentIds,
        presentation,
    });
    const basename = [report, presentation, fiscalYearName]
        .filter(Boolean)
        .join('-')
        .replace(/[^\w.-]/g, '-');
    const pdf = usePdfDownload(
        async () =>
            (
                await axios.post<Blob>(`${endpoint}/pdf`, filters, {
                    responseType: 'blob',
                })
            ).data,
        `${basename}.pdf`,
    );

    return (
        <>
            <FinancialReportExportButton
                exporting={exporting}
                selectedYearId={selectedYearId}
                comparisonYearId={comparisonYearId}
                branchId={branchId}
                departmentId={departmentId}
                onExport={(payload) =>
                    void exportData({
                        ...payload,
                        ...(presentation && { presentation }),
                    })
                }
            />
            {/* Di ponsel hanya teks "PDF" agar pemilih tahun fiskal tetap terbaca. */}
            <Button
                type="button"
                variant="secondary"
                size="sm"
                className="max-md:h-11 max-md:min-h-11"
                aria-label={
                    pdf.isPending
                        ? t('document_pdf.ui.downloading')
                        : t('document_pdf.ui.download')
                }
                disabled={!selectedYearId || pdf.isPending}
                onClick={() => pdf.mutate()}
                data-testid="financial-report-pdf"
            >
                {pdf.isPending ? (
                    <Loader2 className="size-3.5 animate-spin" />
                ) : (
                    <FileText className="size-3.5 max-md:hidden" />
                )}
                <span className={pdf.isPending ? 'max-md:hidden' : undefined}>
                    {t('financial_reports.pdf.button')}
                </span>
            </Button>
        </>
    );
}
