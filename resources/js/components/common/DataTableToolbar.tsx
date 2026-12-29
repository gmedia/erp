'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuCheckboxItem,
    DropdownMenuContent,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { useTranslation } from '@/contexts/i18n-context';
import { cn } from '@/lib/utils';
import type { MobileColumnLabel } from '@/types/table';
import { Column, Table } from '@tanstack/react-table';
import {
    ArrowDown,
    ArrowUp,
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
    /** Sembunyikan kotak pencarian (mis. tabel referensi tanpa pencarian server). */
    hideSearch?: boolean;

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
    hideExport?: boolean;

    // Table instance for column visibility
    table: Table<T>;
    /** Tampilkan pemilih urutan di ponsel saat tabel dirender sebagai kartu. */
    mobileSort?: boolean;
}

function getMobileSortLabel<T>(column: Column<T, unknown>): MobileColumnLabel {
    const meta = column.columnDef.meta as
        { mobileLabel?: MobileColumnLabel } | undefined;
    return meta?.mobileLabel ?? column.id;
}

function MobileSortControl<T>({ table }: Readonly<{ table: Table<T> }>) {
    const { t } = useTranslation();
    const current = table.getState().sorting[0];
    const sortableColumns = table
        .getAllLeafColumns()
        .filter(
            (column) =>
                column.getCanSort() &&
                column.id !== 'select' &&
                column.id !== 'actions' &&
                column.id !== 'actions_custom',
        );

    if (sortableColumns.length === 0) return null;

    // Urutan awal dari backend bisa memakai kolom yang tidak ditampilkan
    // (mis. `created_at`). Nilai itu tidak punya opsi di pemilih, sehingga
    // Radix Select menampilkan teks kosong. Anggap sebagai "Urutan bawaan"
    // agar pemilih selalu punya label.
    const activeId = sortableColumns.some((column) => column.id === current?.id)
        ? current?.id
        : undefined;

    return (
        <div
            className="flex items-center gap-1 md:hidden"
            data-testid="mobile-sort-control"
        >
            <Select
                value={activeId ?? 'none'}
                onValueChange={(value) => {
                    if (value === 'none') {
                        table.resetSorting();
                        return;
                    }
                    table.setSorting([
                        { id: value, desc: current?.desc ?? false },
                    ]);
                }}
            >
                <SelectTrigger
                    className="h-11 min-w-24"
                    aria-label={t('table.sort_by')}
                    data-testid="mobile-sort-select"
                >
                    <SelectValue placeholder={t('table.sort_by')} />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem value="none">
                        {t('table.sort_default')}
                    </SelectItem>
                    {sortableColumns.map((column) => {
                        const label = getMobileSortLabel(column);
                        return (
                            <SelectItem key={column.id} value={column.id}>
                                {typeof label === 'string' ? (
                                    label
                                ) : (
                                    <LabelText label={label} />
                                )}
                            </SelectItem>
                        );
                    })}
                </SelectContent>
            </Select>
            {activeId && current ? (
                <Button
                    variant="secondary"
                    size="sm"
                    className="size-11 shrink-0"
                    aria-label={
                        current.desc
                            ? t('table.sort_desc')
                            : t('table.sort_asc')
                    }
                    data-testid="mobile-sort-direction"
                    onClick={() =>
                        table.setSorting([
                            { id: current.id, desc: !current.desc },
                        ])
                    }
                >
                    {current.desc ? (
                        <ArrowDown className="size-4" />
                    ) : (
                        <ArrowUp className="size-4" />
                    )}
                </Button>
            ) : null}
        </div>
    );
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
    hideSearch = false,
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
    hideExport = false,
    table,
    mobileSort = false,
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

    const toolbarClassName = cn(
        'flex gap-2 py-4 max-md:py-1',
        mobileSort
            ? 'flex-col max-md:gap-2 md:flex-row md:flex-wrap md:items-center'
            : 'flex-wrap items-center max-md:gap-1',
    );
    const searchWrapperClassName = cn(
        'relative min-w-0',
        mobileSort ? 'w-full md:max-w-sm md:flex-1' : 'flex-1 sm:max-w-sm',
    );
    const controlsClassName = cn(
        'flex min-w-0 items-center gap-2',
        mobileSort
            ? cn(
                  'w-full flex-wrap',
                  'md:ml-auto md:w-auto md:flex-initial md:flex-nowrap md:overflow-visible',
                  'max-md:[&_button]:h-11 max-md:[&_button]:min-w-11 max-md:[&_button]:shrink-0',
              )
            : cn(
                  // Ponsel: blok aksi selebar isinya (tidak menyusut) agar tombol terakhir tidak
                  // terpotong; kolom pencarian mengambil sisa lebar baris.
                  'ml-auto max-w-full flex-none flex-nowrap overflow-x-auto pb-1',
                  'sm:w-auto sm:flex-initial sm:overflow-visible sm:pb-0',
                  'max-md:[&_button]:shrink-0',
              ),
    );

    return (
        <div className={toolbarClassName} data-testid="data-table-toolbar">
            {!hideSearch && (
                <div className={searchWrapperClassName}>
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
            )}

            {/*
             * Kartu ponsel: search satu baris penuh, aksi membungkus di baris
             * kedua tanpa geser horizontal. Tabel ponsel tetap satu baris agar
             * baris data pertama tetap ringkas (issue #687).
             */}
            <div className={controlsClassName}>
                {hideSearch && filterFields.length === 0 ? null : (
                    <>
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
                    </>
                )}

                {onAdd && (
                    <Button
                        size="sm"
                        className="max-md:h-11 max-md:min-w-11 max-md:px-4"
                        onClick={onAdd}
                        aria-label={t('shell.add')}
                        data-testid="add-button"
                    >
                        <PlusCircle className="h-4 w-4 sm:mr-2" />
                        <span>{t('shell.add')}</span>
                    </Button>
                )}

                {extraActions}

                {!hideExport && (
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
                )}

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
                                    {hiddenColumnCount > 0 && (
                                        <span
                                            className="ml-1 inline-flex h-4 min-w-4 items-center justify-center rounded-full bg-primary px-1 text-[10px] leading-none font-semibold text-primary-foreground md:hidden"
                                            data-testid="hidden-columns-indicator"
                                            aria-label={hiddenColumnsLabel}
                                        >
                                            {hiddenColumnCount}
                                            <span className="sr-only">
                                                {hiddenColumnsLabel}
                                            </span>
                                        </span>
                                    )}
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
                                className="max-md:hidden"
                                aria-label={hiddenColumnsLabel}
                                data-testid="hidden-columns-indicator-desktop"
                            >
                                {hiddenColumnsLabel}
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

            {mobileSort ? (
                <div className="w-full md:hidden">
                    <MobileSortControl table={table} />
                </div>
            ) : null}
        </div>
    );
}
