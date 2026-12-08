'use client';

import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import type { FilterState } from '@/hooks/useCrudFilters';
import { useExport } from '@/hooks/useExport';
import { FileSpreadsheet, Loader2 } from 'lucide-react';

/** Ekspor CSV memakai endpoint ekspor yang sama dengan Excel (`format=csv`) dan filter aktif halaman. */
export function ExportCsvButton({
    endpoint,
    filters,
}: Readonly<{ endpoint: string; filters: FilterState }>) {
    const { t } = useTranslation();
    const { exporting, exportData } = useExport({ endpoint });

    return (
        <Button
            variant="secondary"
            size="sm"
            className="max-md:h-11 max-md:min-w-11"
            disabled={exporting}
            aria-label={t('page.project_profitability.export_csv')}
            data-testid="export-csv-button"
            onClick={() =>
                void exportData({
                    ...Object.fromEntries(
                        Object.entries(filters).map(([key, value]) => [
                            key,
                            value === undefined ? undefined : String(value),
                        ]),
                    ),
                    format: 'csv',
                })
            }
        >
            {exporting ? (
                <Loader2 className="h-4 w-4 animate-spin sm:mr-2" />
            ) : (
                <FileSpreadsheet className="h-4 w-4 sm:mr-2" />
            )}
            <span className="hidden sm:inline">
                {t('page.project_profitability.export_csv')}
            </span>
        </Button>
    );
}
