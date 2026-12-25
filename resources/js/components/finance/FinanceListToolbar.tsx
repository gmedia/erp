'use client';

import { FilterDatePicker } from '@/components/common/FilterDatePicker';
import { FINANCE_DIRECTIONS } from '@/components/finance/useEligibleDocuments';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslation } from '@/contexts/i18n-context';
import { Plus, RotateCcw, Search } from 'lucide-react';

export interface FinanceDateFilter {
    /** Kunci filter di state daftar (mis. `dateFrom`). */
    key: string;
    /** Sufiks kunci terjemahan label (mis. `date_from`). */
    labelKey: string;
    /** Sufiks `data-testid` (mis. `date-from`). */
    testIdSuffix: string;
    /** Kelas lebar pembungkus (mis. `w-[10.5rem]`). */
    widthClass: string;
}

function FinanceSelectFilter({
    value,
    onChange,
    ariaLabel,
    testId,
    allLabel,
    options,
}: Readonly<{
    value: string;
    onChange: (value: string) => void;
    ariaLabel: string;
    testId: string;
    allLabel: string;
    options: readonly { value: string; label: string }[];
}>) {
    return (
        <div className="w-[10rem] shrink-0">
            <Select
                value={value === '' ? 'all' : value}
                onValueChange={(next) => onChange(next === 'all' ? '' : next)}
            >
                <SelectTrigger aria-label={ariaLabel} data-testid={testId}>
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem value="all">{allLabel}</SelectItem>
                    {options.map((option) => (
                        <SelectItem key={option.value} value={option.value}>
                            {option.label}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
        </div>
    );
}

/**
 * Toolbar filter daftar Kontrabon/Giro Mundur: pencarian, arah, status, filter
 * tanggal, reset, dan tombol buat. Kunci terjemahan dan `data-testid` dibentuk
 * dari `i18nPrefix` (mis. `page.kontrabon`) dan `testIdPrefix` (mis. `kontrabon`).
 */
export function FinanceListToolbar({
    i18nPrefix,
    testIdPrefix,
    search,
    onSearchChange,
    filters,
    onFilterChange,
    onReset,
    statuses,
    dateFilters,
    onCreate,
    canCreate,
    showDirectionFilter = true,
    hideCreateWhenForbidden = false,
}: Readonly<{
    i18nPrefix: string;
    testIdPrefix: string;
    search: string;
    onSearchChange: (value: string) => void;
    filters: Readonly<Record<string, string>>;
    onFilterChange: (key: string, value: string) => void;
    onReset: () => void;
    statuses: readonly string[];
    dateFilters: readonly FinanceDateFilter[];
    onCreate: () => void;
    canCreate: boolean;
    showDirectionFilter?: boolean;
    hideCreateWhenForbidden?: boolean;
}>) {
    const { t } = useTranslation();
    const hasFilters =
        search !== '' || Object.values(filters).some((value) => value !== '');

    return (
        <div
            className="flex flex-wrap items-center gap-2"
            data-testid={`${testIdPrefix}-toolbar`}
        >
            <div className="relative min-w-[14rem] flex-1 sm:max-w-sm">
                <Search
                    aria-hidden="true"
                    className="pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-muted-foreground"
                />
                <Input
                    value={search}
                    onChange={(event) => onSearchChange(event.target.value)}
                    placeholder={t(`${i18nPrefix}.search_placeholder`)}
                    aria-label={t('common.search')}
                    className="rounded-lg pl-8"
                    data-testid={`${testIdPrefix}-search`}
                />
            </div>

            {showDirectionFilter ? (
                <FinanceSelectFilter
                    value={filters.direction ?? ''}
                    onChange={(value) => onFilterChange('direction', value)}
                    ariaLabel={t(`${i18nPrefix}.direction`)}
                    testId={`${testIdPrefix}-direction-filter`}
                    allLabel={t(`${i18nPrefix}.all_directions`)}
                    options={FINANCE_DIRECTIONS.map((direction) => ({
                        value: direction,
                        label: t(`${i18nPrefix}.direction.${direction}`),
                    }))}
                />
            ) : null}

            <FinanceSelectFilter
                value={filters.status ?? ''}
                onChange={(value) => onFilterChange('status', value)}
                ariaLabel={t(`${i18nPrefix}.status`)}
                testId={`${testIdPrefix}-status-filter`}
                allLabel={t(`${i18nPrefix}.all_statuses`)}
                options={statuses.map((status) => ({
                    value: status,
                    label: t(`${i18nPrefix}.status.${status}`),
                }))}
            />

            {dateFilters.map((filter) => (
                <div
                    key={filter.key}
                    className={`${filter.widthClass} shrink-0`}
                >
                    <FilterDatePicker
                        inlineLabel
                        label={t(`${i18nPrefix}.${filter.labelKey}`)}
                        value={filters[filter.key] ?? ''}
                        onChange={(event) =>
                            onFilterChange(filter.key, event.target.value)
                        }
                        testId={`${testIdPrefix}-${filter.testIdSuffix}`}
                    />
                </div>
            ))}

            {hasFilters ? (
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    onClick={onReset}
                >
                    <RotateCcw className="size-3.5" />
                    {t(`${i18nPrefix}.reset_filters`)}
                </Button>
            ) : null}

            {hideCreateWhenForbidden && !canCreate ? null : (
                <Button
                    type="button"
                    className="ml-auto"
                    onClick={onCreate}
                    disabled={!canCreate}
                    data-testid={`${testIdPrefix}-create`}
                >
                    <Plus className="size-3.5" />
                    {t(`${i18nPrefix}.create`)}
                </Button>
            )}
        </div>
    );
}
