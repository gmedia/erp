import { useTranslatableText } from '@/components/common/TranslatedText';
import { Button } from '@/components/ui/button';
import { Download, Loader2 } from 'lucide-react';

interface FinancialReportExportButtonProps {
    readonly exporting: boolean;
    readonly selectedYearId: number;
    readonly comparisonYearId?: number;
    readonly branchId?: string | null;
    readonly departmentId?: string | null;
    readonly onExport: (payload: Record<string, string>) => void;
}

export function FinancialReportExportButton({
    exporting,
    selectedYearId,
    comparisonYearId,
    branchId,
    departmentId,
    onExport,
}: FinancialReportExportButtonProps) {
    const label = useTranslatableText(
        exporting
            ? { key: 'reports.financial.exporting', fallback: 'Exporting...' }
            : { key: 'reports.financial.export', fallback: 'Export' },
    );

    return (
        <Button
            type="button"
            variant="secondary"
            size="sm"
            className="max-md:h-11 max-md:min-h-11"
            disabled={!selectedYearId || exporting}
            onClick={() =>
                onExport({
                    fiscal_year_id: String(selectedYearId),
                    ...(comparisonYearId && {
                        comparison_year_id: String(comparisonYearId),
                    }),
                    ...(branchId && { branch_id: branchId }),
                    ...(departmentId && { department_id: departmentId }),
                })
            }
        >
            {exporting ? (
                <Loader2 className="size-3.5 animate-spin" />
            ) : (
                <Download className="size-3.5" />
            )}
            {label}
        </Button>
    );
}
