import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import type { FilterState } from '@/hooks/useCrudFilters';
import { useExport } from '@/hooks/useExport';
import { Download, Loader2 } from 'lucide-react';

export function DemandForecastExportButton({
    filters,
}: Readonly<{ filters: FilterState }>) {
    const { t } = useTranslation();
    const { exporting, exportData } = useExport({
        endpoint: '/api/reports/demand-forecast/export',
        method: 'get',
    });

    return (
        <Button
            variant="secondary"
            size="sm"
            className="max-md:h-11 max-md:min-w-11"
            disabled={exporting}
            aria-label={t('demand_forecast.export')}
            data-testid="demand-forecast-export"
            onClick={() =>
                void exportData(
                    Object.fromEntries(
                        Object.entries(filters).map(([key, value]) => [
                            key,
                            value === undefined ? undefined : String(value),
                        ]),
                    ),
                )
            }
        >
            {exporting ? (
                <Loader2 className="h-4 w-4 animate-spin sm:mr-2" />
            ) : (
                <Download className="h-4 w-4 sm:mr-2" />
            )}
            <span className="hidden sm:inline">
                {t('demand_forecast.export')}
            </span>
        </Button>
    );
}
