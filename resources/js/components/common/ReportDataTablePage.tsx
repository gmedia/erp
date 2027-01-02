'use client';

import { DataTable } from '@/components/common/DataTableCore';
import { HelpHint } from '@/components/common/HelpHint';
import { PageHeader } from '@/components/common/PageHeader';
import {
    LabelText,
    type TranslatableLabel,
    useTranslatableText,
} from '@/components/common/TranslatedText';
import type { FieldDescriptor } from '@/components/common/filters';
import { useTranslation } from '@/contexts/i18n-context';
import type { FilterState } from '@/hooks/useCrudFilters';
import { useCrudFilters } from '@/hooks/useCrudFilters';
import { useCrudQuery } from '@/hooks/useCrudQuery';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import {
    formatCurrencyByRegionalSettings,
    formatNumberByRegionalSettings,
} from '@/utils/number-format';
import type {
    ColumnDef,
    OnChangeFn,
    Row,
    RowSelectionState,
} from '@tanstack/react-table';
import { Filter, X } from 'lucide-react';
import {
    type ReactNode,
    useCallback,
    useEffect,
    useRef,
    useState,
} from 'react';
import { Helmet } from 'react-helmet-async';

type BreadcrumbItem = {
    title: string;
    titleKey?: string;
    href: string;
};

/** Resolves an i18n key; falls back when the key has no translation. */
function resolveTitle(
    t: (key: string) => string,
    key: string | undefined,
    fallback: string,
): string {
    if (!key) {
        return fallback;
    }
    const translated = t(key);
    return translated === key ? fallback : translated;
}

/**
 * Mengambil label header kolom (yang dapat diterjemahkan) dari definisi kolom
 * agar ringkasan total memakai judul yang sama dengan header tabel.
 */
function resolveColumnHeaderLabel<TData>(
    columns: readonly ColumnDef<TData>[],
    columnId: string,
): TranslatableLabel | undefined {
    const column = columns.find(
        (item) =>
            item.id === columnId ||
            (item as { accessorKey?: string }).accessorKey === columnId,
    );
    const meta = column?.meta as
        { headerLabel?: TranslatableLabel } | undefined;

    return meta?.headerLabel;
}

export function createReportBreadcrumbs(
    title: string,
    href: string,
    titleKey?: string,
): BreadcrumbItem[] {
    return [
        {
            title: 'Reports',
            titleKey: 'reports.breadcrumbGroup',
            href: '#',
        },
        { title, titleKey, href },
    ];
}

export function createEmptyReportFilters<const TKeys extends readonly string[]>(
    fields: TKeys,
): Record<TKeys[number] | 'search', string> {
    return Object.fromEntries(
        ['search', ...fields].map((field) => [field, '']),
    ) as Record<TKeys[number] | 'search', string>;
}

type ReportDataTablePageProps<
    TData,
    TFilters extends FilterState = FilterState,
> = {
    title: string;
    /** Kunci i18n judul H1; `title` dipakai sebagai fallback. */
    titleKey?: string;
    /** Kunci i18n penjelasan singkat di samping judul H1. */
    titleHint?: string;
    description?: string;
    descriptionKey?: string;
    breadcrumbs: BreadcrumbItem[];
    columns: ColumnDef<TData>[];
    filterFields: FieldDescriptor[];
    initialFilters: TFilters;
    endpoint: string;
    queryKey: string[];
    entityName: string;
    exportEndpoint: string;
    onView?: (item: TData) => void;
    children?: ReactNode;
    /**
     * Filter yang wajib dipilih sebelum query dijalankan (mis. `budget_id`,
     * `account_id`). Selama kosong, halaman menampilkan empty state
     * instruktif dan tidak memanggil API (W4-19/W4-22).
     */
    requiredFilters?: readonly (keyof TFilters & string)[];
    /** Kunci i18n untuk pesan empty state saat `requiredFilters` belum lengkap. */
    requiredFilterHintKey?: string;
    /**
     * Filter yang diisi otomatis dari `/api/reports/default-filters` saat halaman
     * pertama dibuka (issue #651), mis. `fiscal_year_id` atau `budget_id`.
     */
    defaultFilterKeys?: readonly (keyof TFilters & string)[];
    /** Kolom sekunder yang disembunyikan default (aktif via menu Columns). */
    defaultColumnVisibility?: Record<string, boolean>;
    summaryColumns?: readonly ReportSummaryColumn[];
    /** Total hanya tampil di ponsel agar laporan lama tetap identik di desktop. */
    summaryMobileOnly?: boolean;
    /**
     * Tata letak ponsel. Default `cards` mengikuti `DataTableCore` sehingga
     * daftar admin/log/stok yang memakai halaman ini tetap berkartu. Halaman
     * laporan yang memang harus berupa tabel di ponsel (mis. Register Aset)
     * mengirim `table` secara eksplisit.
     */
    mobileLayout?: 'cards' | 'table';
    /** Batas baris detail kartu ponsel; default 3. */
    mobileDetailLimit?: number;
    /** Slot di atas tabel (mis. kartu KPI) yang menerima ringkasan server atas seluruh hasil filter. */
    renderSummary?: (
        summary: ReportSummary | undefined,
        status: { isLoading: boolean },
    ) => ReactNode;
    /** Aksi tambahan toolbar (mis. ekspor CSV) yang menerima filter aktif. */
    renderToolbarActions?: (
        filters: FilterState,
        context: ReportToolbarContext<TData>,
    ) => ReactNode;
    rowSelection?: RowSelectionState;
    onRowSelectionChange?: OnChangeFn<RowSelectionState>;
    getRowId?: (row: TData, index: number) => string;
    enableRowSelection?: boolean | ((row: Row<TData>) => boolean);
};

export type ReportToolbarContext<TData> = {
    rows: TData[];
    selectedRows: TData[];
    rowSelection: RowSelectionState;
    clearSelection: () => void;
};

export type ReportSummaryColumn = {
    key: string;
    label: TranslatableLabel;
    columnId?: string;
    format?: 'currency' | 'percent';
};

type ActiveDefaultFilter = {
    keys: string[];
    label: TranslatableLabel;
    display: string;
    values: Record<string, string>;
};

function formatSummaryAmount(
    value: string | number | undefined,
    format: ReportSummaryColumn['format'] = 'currency',
): string {
    if (value === undefined || value === '') {
        return '-';
    }

    if (format === 'percent') {
        return `${formatNumberByRegionalSettings(value, {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2,
        })}%`;
    }

    return formatCurrencyByRegionalSettings(value);
}

export type ReportSummary = {
    as_of_date?: string;
    totals?: Record<string, string | number>;
    [key: string]: unknown;
};

function summaryValue(
    summary: ReportSummary,
    key: string,
): string | number | undefined {
    const value = summary.totals?.[key] ?? summary[key];

    return typeof value === 'string' || typeof value === 'number'
        ? value
        : undefined;
}

export function ReportPageDescription({
    descriptionKey,
}: Readonly<{ descriptionKey: string }>) {
    const { t } = useTranslation();

    return <>{t(descriptionKey)}</>;
}

function ReportSummaryAsOf({ summary }: Readonly<{ summary: ReportSummary }>) {
    const { t } = useTranslation();

    if (!summary.as_of_date) {
        return null;
    }

    return (
        <p
            data-testid="report-as-of"
            className="px-2 text-xs text-muted-foreground"
        >
            {t('reports.asOfDate').replace(
                '{date}',
                formatDateByRegionalSettings(summary.as_of_date),
            )}
        </p>
    );
}

function buildSummaryRow(
    summary: ReportSummary,
    columns: readonly ReportSummaryColumn[],
    label: string,
) {
    return {
        label,
        values: Object.fromEntries(
            columns.map((column) => [
                column.columnId ?? column.key,
                <span
                    key={column.key}
                    data-testid={`report-total-${column.key}`}
                    className="font-medium text-foreground"
                >
                    {formatSummaryAmount(
                        summaryValue(summary, column.key),
                        column.format,
                    )}
                </span>,
            ]),
        ),
    };
}

function MobileTotals({
    summary,
    columns,
}: Readonly<{
    summary: ReportSummary;
    columns: readonly ReportSummaryColumn[];
}>) {
    const { t } = useTranslation();

    return (
        <>
            <span className="font-medium text-foreground">
                {t('reports.totalRow')}
            </span>
            {columns.map((column) => (
                <span key={column.key}>
                    <span className="text-muted-foreground">
                        <LabelText label={column.label} />
                    </span>{' '}
                    <span className="font-medium text-foreground tabular-nums">
                        {formatSummaryAmount(
                            summaryValue(summary, column.key),
                            column.format,
                        )}
                    </span>
                </span>
            ))}
        </>
    );
}

function hasAllRequiredFilters(
    filters: Record<string, unknown>,
    required: readonly string[] | undefined,
): boolean {
    if (!required || required.length === 0) {
        return true;
    }

    return required.every((key) => {
        const value = filters[key];
        return value !== undefined && value !== null && String(value) !== '';
    });
}

function ActiveDefaultFilterRemoveButton({
    item,
    onClear,
}: Readonly<{
    item: ActiveDefaultFilter;
    onClear: (item: ActiveDefaultFilter) => void;
}>) {
    const { t } = useTranslation();
    const labelText = useTranslatableText(item.label);

    return (
        <button
            type="button"
            aria-label={t('reports.clearFilter').replace('{label}', labelText)}
            className={[
                'ml-0.5 rounded-full p-0.5 text-muted-foreground',
                'transition-colors hover:bg-background hover:text-foreground',
            ].join(' ')}
            onClick={() => onClear(item)}
        >
            <X className="size-3" aria-hidden />
        </button>
    );
}

function ActiveDefaultFilterChip({
    item,
    onClear,
}: Readonly<{
    item: ActiveDefaultFilter;
    onClear: (item: ActiveDefaultFilter) => void;
}>) {
    const labelText = useTranslatableText(item.label).trim();
    const display = item.display.trim();
    // Nilai bisa sudah memuat label (mis. label "Anggaran" + nilai
    // "Anggaran Operasional 2026"). Jangan ulangi label agar chip tidak
    // berbunyi "Anggaran Anggaran Operasional 2026".
    const repeatsLabel =
        labelText !== '' &&
        display.toLowerCase().includes(labelText.toLowerCase());

    return (
        <span
            data-testid={`report-active-filter-${item.keys[0]}`}
            className={[
                'inline-flex items-center gap-1 rounded-full',
                'border border-border bg-muted/60 py-0.5 pr-1 pl-2 text-xs max-md:py-0',
            ].join(' ')}
        >
            {repeatsLabel ? null : <LabelText label={item.label} />}
            <span className="font-medium text-foreground">{item.display}</span>
            <ActiveDefaultFilterRemoveButton item={item} onClear={onClear} />
        </span>
    );
}

function ReportSelectFilterPrompt({
    hintKey,
    entityName,
}: Readonly<{ hintKey?: string; entityName: string }>) {
    const { t } = useTranslation();
    const hint = hintKey
        ? t(hintKey)
        : t('reports.selectFilterDefault').replace('{entity}', entityName);

    return (
        <div
            data-testid="report-filter-prompt"
            className="sticky left-0 flex w-[min(100%,calc(100vw_-_3rem))] flex-col items-center justify-center gap-2 rounded-lg border border-dashed px-4 py-16 text-center"
        >
            <Filter className="size-8 text-muted-foreground" aria-hidden />
            <p className="text-sm font-medium text-foreground">
                {t('reports.selectFilterTitle')}
            </p>
            <p className="max-w-md text-sm break-words text-muted-foreground">
                {hint}
            </p>
        </div>
    );
}

export function ReportDataTablePage<
    TData,
    TFilters extends FilterState = FilterState,
>({
    title: fallbackTitle,
    titleKey,
    titleHint,
    description,
    descriptionKey,
    breadcrumbs: fallbackBreadcrumbs,
    columns,
    filterFields,
    initialFilters,
    endpoint,
    queryKey,
    entityName,
    exportEndpoint,
    onView,
    children,
    requiredFilters,
    requiredFilterHintKey,
    defaultFilterKeys,
    defaultColumnVisibility,
    summaryColumns,
    summaryMobileOnly = false,
    mobileLayout = 'cards',
    mobileDetailLimit,
    renderSummary,
    renderToolbarActions,
    rowSelection,
    onRowSelectionChange,
    getRowId,
    enableRowSelection,
}: Readonly<ReportDataTablePageProps<TData, TFilters>>) {
    const { t } = useTranslation();
    const title = resolveTitle(t, titleKey, fallbackTitle);
    const breadcrumbs = fallbackBreadcrumbs.map((item) =>
        item.titleKey
            ? { ...item, title: resolveTitle(t, item.titleKey, item.title) }
            : item,
    );
    const {
        filters,
        pagination,
        handleFilterChange,
        handleSearchChange,
        handlePageChange,
        handlePageSizeChange,
        resetFilters,
    } = useCrudFilters<TFilters>({
        initialFilters,
    });

    const defaultsApplied = useRef(false);
    const [activeDefaults, setActiveDefaults] = useState<ActiveDefaultFilter[]>(
        [],
    );

    useEffect(() => {
        if (defaultsApplied.current) {
            return;
        }
        defaultsApplied.current = true;

        if (!defaultFilterKeys || defaultFilterKeys.length === 0) {
            return;
        }

        const applyDefaults = async () => {
            try {
                const response = await axios.get(
                    '/api/reports/default-filters',
                );
                const resolved: Partial<TFilters> = {};
                const effectiveValues: Record<string, string> = {};

                for (const key of defaultFilterKeys) {
                    const current = filters[key];
                    const currentValue =
                        current !== undefined && current !== null
                            ? String(current)
                            : '';

                    if (currentValue !== '') {
                        effectiveValues[key] = currentValue;
                        continue;
                    }

                    const value = response.data?.[key];
                    if (
                        value !== undefined &&
                        value !== null &&
                        String(value) !== ''
                    ) {
                        const stringValue = String(value);
                        effectiveValues[key] = stringValue;
                        resolved[key] = stringValue as TFilters[typeof key];
                    }
                }

                const labels = (response.data?.labels ?? {}) as Record<
                    string,
                    string | null
                >;
                const chips: ActiveDefaultFilter[] = [];

                for (const key of defaultFilterKeys) {
                    if (key === 'start_date' || key === 'end_date') {
                        continue;
                    }

                    const value = effectiveValues[key];
                    const display = labels[key];

                    if (value && display) {
                        const field = filterFields.find(
                            (item) => item.name === key,
                        );
                        chips.push({
                            keys: [key],
                            label: field?.label ?? {
                                key: `filter_field.${key}`,
                                fallback: key,
                            },
                            display,
                            values: { [key]: value },
                        });
                    }
                }

                const keys = defaultFilterKeys as readonly string[];
                const startDate = effectiveValues.start_date;
                const endDate = effectiveValues.end_date;

                if (
                    keys.includes('start_date') &&
                    keys.includes('end_date') &&
                    startDate &&
                    endDate
                ) {
                    const periodDisplay = [
                        formatDateByRegionalSettings(startDate),
                        formatDateByRegionalSettings(endDate),
                    ].join(' – ');

                    chips.push({
                        keys: ['start_date', 'end_date'],
                        label: { key: 'reports.period', fallback: 'Period' },
                        display: periodDisplay,
                        values: { start_date: startDate, end_date: endDate },
                    });
                }

                setActiveDefaults(chips);

                if (Object.keys(resolved).length > 0) {
                    handleFilterChange(resolved);
                }
            } catch {
                // Defaults are optional; the filter prompt stays if the request fails.
            }
        };

        void applyDefaults();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const ready = hasAllRequiredFilters(
        filters as Record<string, unknown>,
        requiredFilters,
    );

    const visibleDefaults = activeDefaults.filter((item) =>
        item.keys.every(
            (key) => String(filters[key] ?? '') === item.values[key],
        ),
    );

    const clearActiveDefault = (item: ActiveDefaultFilter) => {
        const cleared: Record<string, string> = {};
        for (const key of item.keys) {
            cleared[key] = '';
        }
        handleFilterChange(cleared as Partial<TFilters>);
        setActiveDefaults((previous) =>
            previous.filter((entry) => entry !== item),
        );
    };

    const { data, isLoading, meta, summary } = useCrudQuery<TData>({
        endpoint,
        queryKey,
        entityName,
        pagination,
        filters,
        enabled: ready,
    });

    const activeRowSelection = rowSelection ?? {};
    const selectedRows =
        getRowId !== undefined
            ? data.filter(
                  (row, index) =>
                      activeRowSelection[getRowId(row, index)] === true,
              )
            : [];

    const clearSelection = useCallback(() => {
        onRowSelectionChange?.({});
    }, [onRowSelectionChange]);

    useEffect(() => {
        if (
            rowSelection === undefined ||
            getRowId === undefined ||
            onRowSelectionChange === undefined
        ) {
            return;
        }

        const validIds = new Set(
            data.map((row, index) => getRowId(row, index)),
        );
        const pruned = Object.fromEntries(
            Object.entries(rowSelection).filter(([key]) => validIds.has(key)),
        ) as RowSelectionState;

        if (Object.keys(pruned).length !== Object.keys(rowSelection).length) {
            onRowSelectionChange(pruned);
        }
    }, [data, getRowId, onRowSelectionChange, rowSelection]);

    const resolvedSummaryColumns = summaryColumns?.map((column) => ({
        ...column,
        label:
            resolveColumnHeaderLabel(columns, column.columnId ?? column.key) ??
            column.label,
    }));

    return (
        <>
            <Helmet>
                <title>{title}</title>
            </Helmet>
            <AppLayout breadcrumbs={breadcrumbs}>
                <div className="flex w-full flex-col gap-3 overflow-x-auto p-4 max-md:gap-0.5 max-md:px-2 max-md:py-1">
                    <PageHeader
                        title={
                            titleHint ? (
                                <span className="inline-flex items-center gap-1.5">
                                    {title}
                                    <HelpHint term={titleHint} />
                                </span>
                            ) : (
                                title
                            )
                        }
                        description={
                            descriptionKey ? (
                                <ReportPageDescription
                                    descriptionKey={descriptionKey}
                                />
                            ) : (
                                description
                            )
                        }
                    />
                    {ready ? null : (
                        <ReportSelectFilterPrompt
                            hintKey={requiredFilterHintKey}
                            entityName={entityName}
                        />
                    )}
                    {ready ? renderSummary?.(summary, { isLoading }) : null}
                    {ready && summary ? (
                        <ReportSummaryAsOf summary={summary} />
                    ) : null}
                    {ready && visibleDefaults.length > 0 ? (
                        <div
                            data-testid="report-active-filters"
                            className="flex flex-wrap items-center gap-2 px-2 max-md:flex-nowrap max-md:overflow-x-auto"
                        >
                            <span className="text-xs font-medium text-muted-foreground max-md:hidden">
                                {t('reports.activeFilters')}
                            </span>
                            {visibleDefaults.map((item) => (
                                <ActiveDefaultFilterChip
                                    key={item.keys.join('+')}
                                    item={item}
                                    onClear={clearActiveDefault}
                                />
                            ))}
                        </div>
                    ) : null}
                    <div>
                        <DataTable
                            columns={columns}
                            data={ready ? data : []}
                            pagination={{
                                page: meta.current_page,
                                per_page: meta.per_page,
                                total: ready ? meta.total : 0,
                                last_page: meta.last_page,
                                from: ready ? (meta.from ?? 0) : 0,
                                to: ready ? (meta.to ?? 0) : 0,
                            }}
                            onPageChange={handlePageChange}
                            onPageSizeChange={handlePageSizeChange}
                            onSearchChange={handleSearchChange}
                            searchPlaceholder={
                                filterFields[0]?.name === 'search'
                                    ? undefined
                                    : t('common.search')
                            }
                            isLoading={isLoading}
                            filterValue={String(filters.search ?? '')}
                            filters={filters}
                            onFilterChange={(newFilters) =>
                                handleFilterChange(
                                    newFilters as Partial<TFilters>,
                                )
                            }
                            onResetFilters={resetFilters}
                            filterFields={filterFields}
                            exportEndpoint={exportEndpoint}
                            extraToolbarActions={renderToolbarActions?.(
                                filters,
                                {
                                    rows: data,
                                    selectedRows,
                                    rowSelection: activeRowSelection,
                                    clearSelection,
                                },
                            )}
                            controlsDisabled={!ready}
                            entityName={entityName}
                            mobileLayout={mobileLayout}
                            mobileDetailLimit={mobileDetailLimit}
                            onView={onView}
                            defaultColumnVisibility={defaultColumnVisibility}
                            rowSelection={rowSelection}
                            onRowSelectionChange={onRowSelectionChange}
                            getRowId={getRowId}
                            enableRowSelection={enableRowSelection}
                            emptyState={ready ? undefined : ''}
                            mobileSummary={
                                ready && resolvedSummaryColumns && summary ? (
                                    <MobileTotals
                                        summary={summary}
                                        columns={resolvedSummaryColumns}
                                    />
                                ) : undefined
                            }
                            summaryRow={
                                ready && resolvedSummaryColumns && summary
                                    ? {
                                          ...buildSummaryRow(
                                              summary,
                                              resolvedSummaryColumns,
                                              t('reports.totalRow'),
                                          ),
                                          mobileOnly: summaryMobileOnly,
                                      }
                                    : undefined
                            }
                        />
                    </div>
                </div>
                {children}
            </AppLayout>
        </>
    );
}
