import { Card, CardContent } from '@/components/ui/card';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslation } from '@/contexts/i18n-context';
import type { ConsolidationRunSummary } from '@/types/consolidation';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import type { ReactNode } from 'react';

const runLabel = (run: ConsolidationRunSummary): string =>
    `${run.run_number} · ${run.parent_company.code} · ${run.fiscal_year.name} · ${formatDateByRegionalSettings(run.as_of_date)} · ${run.reporting_currency.code}`;

interface ConsolidationRunSelectorProps {
    runs: ConsolidationRunSummary[];
    /** Run aktif; bisa berada di luar halaman pertama daftar (deep-link). */
    activeRun: ConsolidationRunSummary | undefined;
    activeUlid: string | null;
    onSelect: (ulid: string) => void;
    children?: ReactNode;
}

export function ConsolidationRunSelector({
    runs,
    activeRun,
    activeUlid,
    onSelect,
    children,
}: Readonly<ConsolidationRunSelectorProps>) {
    const { t } = useTranslation();
    const p = (key: string) => t(`page.consolidation_reports.${key}`);

    return (
        <Card data-testid="consolidation-run-selector">
            <CardContent className="flex flex-col gap-3 pt-4 md:flex-row md:items-end">
                <div className="flex min-w-0 flex-1 flex-col gap-1">
                    <span className="text-xs font-medium text-muted-foreground">
                        {p('select_run')}
                    </span>
                    <Select
                        value={activeUlid ?? ''}
                        onValueChange={onSelect}
                        disabled={runs.length === 0}
                    >
                        <SelectTrigger
                            aria-label={p('select_run')}
                            className="w-full"
                        >
                            <SelectValue
                                placeholder={p('select_run_placeholder')}
                            >
                                {activeRun && (
                                    <span
                                        className="block min-w-0 truncate text-left"
                                        title={runLabel(activeRun)}
                                    >
                                        {runLabel(activeRun)}
                                    </span>
                                )}
                            </SelectValue>
                        </SelectTrigger>
                        <SelectContent>
                            {runs.map((item) => (
                                <SelectItem key={item.ulid} value={item.ulid}>
                                    {runLabel(item)}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </div>
                {children}
            </CardContent>
        </Card>
    );
}
