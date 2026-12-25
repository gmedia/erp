'use client';

import { DataTable } from '@/components/common/DataTableCore';
import { PageBanner } from '@/components/common/PageBanner';
import { PageHeader } from '@/components/common/PageHeader';
import {
    FinanceListToolbar,
    type FinanceDateFilter,
} from '@/components/finance/FinanceListToolbar';
import type { FinanceListState } from '@/components/finance/useFinanceList';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import AppLayout from '@/layouts/app-layout';
import type { ColumnDef } from '@tanstack/react-table';
import type { ReactNode } from 'react';
import { Helmet } from 'react-helmet-async';

/**
 * Cangkang halaman daftar Kontrabon/Giro Mundur: judul, ringkasan, toolbar
 * filter, banner galat muat, dan tabel data. Dialog dan aksi baris tetap milik
 * halaman pemanggil. Kunci terjemahan dibentuk dari `i18nPrefix`
 * (mis. `page.kontrabon`): `.title`, `.description`, `.load_error`, `.empty`.
 */
export function FinanceListPage<T>({
    i18nPrefix,
    testIdPrefix,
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
    hideCreateWhenForbidden = false,
}: Readonly<{
    i18nPrefix: string;
    testIdPrefix: string;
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
    hideCreateWhenForbidden?: boolean;
}>) {
    const { t } = useTranslation();
    const { table, query, filters, pagination, rows, setFilter, reset } = list;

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

                    <FinanceListToolbar
                        i18nPrefix={i18nPrefix}
                        testIdPrefix={testIdPrefix}
                        search={table.search}
                        onSearchChange={table.onSearchChange}
                        filters={filters}
                        onFilterChange={setFilter}
                        onReset={reset}
                        statuses={statuses}
                        dateFilters={dateFilters}
                        onCreate={onCreate}
                        canCreate={canCreate}
                        showDirectionFilter={showDirectionFilter}
                        hideCreateWhenForbidden={hideCreateWhenForbidden}
                    />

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
                        filters={{}}
                        onFilterChange={() => undefined}
                        onResetFilters={reset}
                        exportEndpoint=""
                        hideToolbar
                        entityName={t(`${i18nPrefix}.title`)}
                        emptyState={t(`${i18nPrefix}.empty`)}
                        getExtraActionItems={getExtraActionItems}
                    />
                </div>
            </AppLayout>
        </>
    );
}
