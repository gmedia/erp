'use client';

import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuCheckboxItem,
    DropdownMenuContent,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { useTranslation } from '@/contexts/i18n-context';
import { Table } from '@tanstack/react-table';
import {
    Columns3,
    Download,
    Filter,
    Loader2,
    PlusCircle,
    Search,
} from 'lucide-react';
import * as React from 'react';
import { FilterModal } from './FilterModal';
import type { FieldDescriptor } from './filters';

interface DataTableToolbarProps<T> {
    // Search functionality
    searchValue: string;
    onSearchChange: (value: string) => void;
    onSearchSubmit: (value: string) => void;
    searchPlaceholder: string;

    // Filter functionality
    filterFields: FieldDescriptor[];
    tempFilters: Record<string, string>;
    onTempFiltersChange: (filters: Record<string, string>) => void;
    onApplyFilters: () => void;
    onResetFilters: () => void;
    onClearAllFilters: () => void;
    isFilterModalOpen: boolean;
    setIsFilterModalOpen: (open: boolean) => void;

    // Actions
    onAdd?: () => void;
    extraActions?: React.ReactNode;

    // Export functionality
    onExport: () => void;
    exporting: boolean;
    exportDisabled?: boolean;

    // Table instance for column visibility
    table: Table<T>;
}

function ColumnVisibilityItems<T>({ table }: { table: Table<T> }) {
    return (
        <>
            {table
                .getAllColumns()
                .filter((col) => col.getCanHide())
                .map((col) => (
                    <DropdownMenuCheckboxItem
                        key={col.id}
                        className="capitalize"
                        checked={col.getIsVisible()}
                        onCheckedChange={(value: boolean) =>
                            col.toggleVisibility(!!value)
                        }
                    >
                        {col.id}
                    </DropdownMenuCheckboxItem>
                ))}
        </>
    );
}

/**
 * DataTableToolbar - Toolbar component for data tables
 *
 * Contains search input, filters, add button, export button, and column visibility controls.
 */
export function DataTableToolbar<T>({
    searchValue,
    onSearchChange,
    onSearchSubmit,
    searchPlaceholder,
    filterFields,
    tempFilters,
    onTempFiltersChange,
    onApplyFilters,
    onResetFilters,
    onClearAllFilters,
    isFilterModalOpen,
    setIsFilterModalOpen,
    onAdd,
    extraActions,
    onExport,
    exporting,
    exportDisabled = false,
    table,
}: Readonly<DataTableToolbarProps<T>>) {
    const { t } = useTranslation();
    const hiddenColumnCount = table
        .getAllColumns()
        .filter((col) => col.getCanHide() && !col.getIsVisible()).length;
    const hiddenColumnsLabel = t('table.hidden_columns', {
        count: String(hiddenColumnCount),
    });
    const handleSearchChange = (e: React.ChangeEvent<HTMLInputElement>) => {
        onSearchChange(e.target.value);
    };

    const handleSearchKeyDown = (e: React.KeyboardEvent<HTMLInputElement>) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            onSearchSubmit(e.currentTarget.value);
        }
    };

    return (
        <div className="flex flex-wrap items-center gap-2 py-4 max-md:gap-1 max-md:py-1">
            <div className="relative min-w-0 flex-1 sm:max-w-sm">
                <Search
                    aria-hidden="true"
                    className="pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-muted-foreground"
                />
                <Input
                    placeholder={searchPlaceholder}
                    value={searchValue}
                    onChange={handleSearchChange}
                    onKeyDown={handleSearchKeyDown}
                    className="rounded-[8px] pl-8 text-ellipsis"
                    data-testid="search-input"
                />
            </div>

            {/* Mobile: kontrol dalam satu baris bisa di-scroll, bukan 2-3 baris (W4-15). */}
            <div
                className={
                    'ml-auto flex min-w-0 flex-1 flex-nowrap items-center gap-2 ' +
                    'overflow-x-auto pb-1 max-md:[&_button]:shrink-0' +
                    'sm:w-auto sm:flex-initial sm:overflow-visible sm:pb-0'
                }
            >
                <Button
                    variant="secondary"
                    size="sm"
                    className="max-md:h-11 max-md:min-w-11"
                    onClick={() => setIsFilterModalOpen(true)}
                    aria-label={t('shell.filters')}
                    data-testid="filter-button"
                >
                    <Filter className="h-4 w-4 sm:mr-2" />
                    <span className="hidden sm:inline">
                        {t('shell.filters')}
                    </span>
                </Button>

                <FilterModal
                    open={isFilterModalOpen}
                    onOpenChange={setIsFilterModalOpen}
                    filterFields={filterFields}
                    tempFilters={tempFilters}
                    onTempFiltersChange={onTempFiltersChange}
                    onApply={onApplyFilters}
                    onReset={onResetFilters}
                    onClearAll={onClearAllFilters}
                />

                {onAdd && (
                    <Button
                        size="sm"
                        className="max-md:h-11 max-md:min-w-11"
                        onClick={onAdd}
                        aria-label={t('shell.add')}
                        data-testid="add-button"
                    >
                        <PlusCircle className="h-4 w-4 sm:mr-2" />
                        <span>{t('shell.add')}</span>
                    </Button>
                )}

                {extraActions}

                <Button
                    variant="secondary"
                    size="sm"
                    className="max-md:h-11 max-md:min-w-11"
                    onClick={onExport}
                    disabled={exporting || exportDisabled}
                    aria-label={t('shell.export')}
                    data-testid="export-button"
                >
                    {exporting ? (
                        <Loader2 className="h-4 w-4 animate-spin sm:mr-2" />
                    ) : (
                        <Download className="h-4 w-4 sm:mr-2" />
                    )}
                    <span className="hidden sm:inline">
                        {t('shell.export')}
                    </span>
                </Button>

                <DropdownMenu>
                    <Tooltip>
                        <TooltipTrigger asChild>
                            <DropdownMenuTrigger asChild>
                                <Button
                                    variant="secondary"
                                    size="sm"
                                    className="max-md:h-11 max-md:min-w-11"
                                    aria-label={t('shell.columns')}
                                    data-testid="columns-button"
                                >
                                    <Columns3 className="h-4 w-4 sm:mr-2" />
                                    <span className="hidden sm:inline">
                                        {t('shell.columns')}
                                    </span>
                                </Button>
                            </DropdownMenuTrigger>
                        </TooltipTrigger>
                        <TooltipContent>{t('shell.columns')}</TooltipContent>
                    </Tooltip>
                    <DropdownMenuContent
                        align="end"
                        className="border-border bg-background text-foreground"
                    >
                        <ColumnVisibilityItems table={table} />
                    </DropdownMenuContent>
                </DropdownMenu>

                {hiddenColumnCount > 0 && (
                    <DropdownMenu>
                        <DropdownMenuTrigger asChild>
                            <Button
                                variant="ghost"
                                size="sm"
                                className="max-md:h-11 max-md:min-w-11 max-md:shrink-0"
                                aria-label={hiddenColumnsLabel}
                                data-testid="hidden-columns-indicator"
                            >
                                <span className="max-md:hidden">
                                    {hiddenColumnsLabel}
                                </span>
                                <span className="md:hidden">
                                    {hiddenColumnCount}
                                </span>
                            </Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent
                            align="end"
                            className="border-border bg-background text-foreground"
                        >
                            <ColumnVisibilityItems table={table} />
                        </DropdownMenuContent>
                    </DropdownMenu>
                )}
            </div>
        </div>
    );
}
