'use client';

import { DataTable } from '@/components/common/DataTableCore';
import {
    createDateFilterFields,
    createSelectFilterField,
    translatedOptions,
    type FieldDescriptor,
} from '@/components/common/filters';
import { PageBanner } from '@/components/common/PageBanner';
import { PageHeader } from '@/components/common/PageHeader';
import { FINANCE_DIRECTIONS } from '@/components/finance/useEligibleDocuments';
import type { FinanceListState } from '@/components/finance/useFinanceList';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import AppLayout from '@/layouts/app-layout';
import type { ColumnDef } from '@tanstack/react-table';
import { useMemo, type ReactNode } from 'react';
import { Helmet } from 'react-helmet-async';

export interface FinanceDateFilter {
    /** Kunci filter di state daftar (mis. `dateFrom`). */
    key: string;
    /** Sufiks kunci terjemahan label (mis. `date_from`). */
    labelKey: string;
}

/**
 * Cangkang halaman daftar Kontrabon/Giro Mundur/Uang Muka Pelanggan: judul,
 * ringkasan, banner galat muat, dan `DataTable` dengan toolbar standarnya. Dialog dan aksi baris tetap milik
 * halaman pemanggil. Kunci terjemahan dibentuk dari `i18nPrefix`
 * (mis. `page.kontrabon`): `.title`, `.description`, `.load_error`, `.empty`.
 */
export function FinanceListPage<T>({
    i18nPrefix,
    breadcrumbHref,
    breadcrumbGroupKey = 'menu.accounting',
    list,
    columns,
    summary,
    statuses,
    dateFilters,
    canCreate,
    onCreate,
    getExtraActionItems,
    showDirectionFilter = true,
}: Readonly<{
    i18nPrefix: string;
    breadcrumbHref: string;
    breadcrumbGroupKey?: string;
    list: FinanceListState<T>;
    columns: ColumnDef<T>[];
    summary: ReactNode;
    statuses: readonly string[];
    dateFilters: readonly FinanceDateFilter[];
    canCreate: boolean;
    onCreate: () => void;
    getExtraActionItems: (item: T) => ReactNode[];
    showDirectionFilter?: boolean;
}>) {
    const { t } = useTranslation();
    const { table, query, filters, pagination, rows, applyFilters, reset } =
        list;
    const filterFields = useMemo<FieldDescriptor[]>(
        () => [
            ...(showDirectionFilter
                ? [
                      createSelectFilterField(
                          'direction',
                          {
                              key: `${i18nPrefix}.direction`,
                              fallback: 'Direction',
                          },
                          translatedOptions(
                              `${i18nPrefix}.direction.`,
                              FINANCE_DIRECTIONS.map(
                                  (value) => [value, value] as const,
                              ),
                          ),
                          {
                              key: `${i18nPrefix}.all_directions`,
                              fallback: 'All directions',
                          },
                      ),
                  ]
                : []),
            createSelectFilterField(
                'status',
                { key: `${i18nPrefix}.status`, fallback: 'Status' },
                translatedOptions(
                    `${i18nPrefix}.status.`,
                    statuses.map((value) => [value, value] as const),
                ),
                {
                    key: `${i18nPrefix}.all_statuses`,
                    fallback: 'All statuses',
                },
            ),
            ...createDateFilterFields(
                dateFilters.map(({ key, labelKey }) => {
                    const label = {
                        key: `${i18nPrefix}.${labelKey}`,
                        fallback: 'Date',
                    };

                    return { name: key, label, placeholder: label };
                }),
            ),
        ],
        [dateFilters, i18nPrefix, showDirectionFilter, statuses],
    );

    return (
        <>
            <Helmet>
                <title>{t(`${i18nPrefix}.title`)}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    { title: t(breadcrumbGroupKey), href: '#' },
                    { title: t(`${i18nPrefix}.title`), href: breadcrumbHref },
                ]}
            >
                <div className="flex w-full flex-col gap-3 p-4 max-md:gap-2 max-md:px-2 max-md:py-1">
                    <PageHeader
                        title={t(`${i18nPrefix}.title`)}
                        description={t(`${i18nPrefix}.description`)}
                    />

                    {summary}

                    {query.isError ? (
                        <PageBanner
                            tone="destructive"
                            title={t(`${i18nPrefix}.load_error`)}
                            action={
                                <Button
                                    type="button"
                                    variant="link"
                                    size="sm"
                                    className="h-auto p-0 text-current"
                                    onClick={() => void query.refetch()}
                                >
                                    {t('common.refresh')}
                                </Button>
                            }
                        />
                    ) : null}

                    <DataTable<T>
                        columns={columns}
                        data={rows}
                        pagination={pagination}
                        onPageChange={table.setPage}
                        onPageSizeChange={table.onPageSizeChange}
                        onSearchChange={table.onSearchChange}
                        isLoading={query.isLoading}
                        filterValue={table.search}
                        filters={filters}
                        onFilterChange={applyFilters}
                        onResetFilters={reset}
                        filterFields={filterFields}
                        searchPlaceholder={t(
                            `${i18nPrefix}.search_placeholder`,
                        )}
                        onAdd={canCreate ? onCreate : undefined}
                        emptyState={t(`${i18nPrefix}.empty`)}
                        getExtraActionItems={getExtraActionItems}
                    />
                </div>
            </AppLayout>
        </>
    );
}
