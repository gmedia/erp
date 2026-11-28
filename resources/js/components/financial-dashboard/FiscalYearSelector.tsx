import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslation } from '@/contexts/i18n-context';
import { memo } from 'react';
import type { FiscalYear } from '../../hooks/useFinancialDashboard';

interface FiscalYearSelectorProps {
    readonly fiscalYears: FiscalYear[];
    readonly selectedYearId: number | null;
    readonly comparisonYearId: number | null;
    readonly onYearChange: (yearId: number | null) => void;
    readonly onComparisonYearChange: (yearId: number | null) => void;
}

export const FiscalYearSelector = memo<FiscalYearSelectorProps>(
    function FiscalYearSelector({
        fiscalYears,
        selectedYearId,
        comparisonYearId,
        onYearChange,
        onComparisonYearChange,
    }) {
        const { t } = useTranslation();
        const selectedValue = fiscalYears
            .find((year) => Number(year.id) === Number(selectedYearId))
            ?.id.toString();

        return (
            <div className="flex w-full flex-col gap-2 sm:w-auto sm:flex-row sm:items-center sm:gap-2">
                <div>
                    <label htmlFor="fiscal-year-select" className="sr-only">
                        {t('financialDashboard.fiscal_year_label')}
                    </label>
                    <Select
                        value={selectedValue}
                        onValueChange={(value) =>
                            onYearChange(value ? Number(value) : null)
                        }
                    >
                        <SelectTrigger
                            id="fiscal-year-select"
                            className="w-full shrink-0 sm:w-[170px]"
                        >
                            <SelectValue
                                placeholder={t(
                                    'financialDashboard.select_fiscal_year',
                                )}
                            />
                        </SelectTrigger>
                        <SelectContent>
                            {fiscalYears.map((year) => (
                                <SelectItem
                                    key={year.id}
                                    value={year.id.toString()}
                                >
                                    {year.name}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </div>

                <div>
                    <label htmlFor="comparison-year-select" className="sr-only">
                        {t('financialDashboard.compare_with')}
                    </label>
                    <Select
                        value={comparisonYearId?.toString() || 'none'}
                        onValueChange={(value) =>
                            onComparisonYearChange(
                                value === 'none' ? null : Number(value),
                            )
                        }
                    >
                        <SelectTrigger
                            id="comparison-year-select"
                            className="w-full shrink-0 sm:w-[170px]"
                        >
                            <span className="text-muted-foreground">
                                {t('financialDashboard.vs')}
                            </span>
                            <SelectValue
                                placeholder={t('financialDashboard.none')}
                            />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="none">
                                {t('financialDashboard.none')}
                            </SelectItem>
                            {fiscalYears
                                .filter((year) => year.id !== selectedYearId)
                                .map((year) => (
                                    <SelectItem
                                        key={year.id}
                                        value={year.id.toString()}
                                    >
                                        {year.name}
                                    </SelectItem>
                                ))}
                        </SelectContent>
                    </Select>
                </div>
            </div>
        );
    },
);
