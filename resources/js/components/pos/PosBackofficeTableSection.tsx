'use client';

import { useQuery, useQueryClient } from '@tanstack/react-query';
import type { ColumnDef } from '@tanstack/react-table';
import type { ReactNode } from 'react';

import { AsyncSelect } from '@/components/common/AsyncSelect';
import { DataTable } from '@/components/common/DataTableCore';
import type { FieldDescriptor } from '@/components/common/filters';
import { PageHeader } from '@/components/common/PageHeader';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import { useCrudFilters, type FilterState } from '@/hooks/useCrudFilters';
import axios from '@/lib/axios';

export type PosBackofficeListMeta = {
    current_page: number;
    per_page: number;
    total: number;
    last_page: number;
    from?: number;
    to?: number;
};

export type PosBackofficeListResponse<T> = {
    data: T[];
    meta: PosBackofficeListMeta;
};

type PosBackofficeListOptions = {
    endpoint: string;
    queryKey: readonly unknown[];
    initialFilters: Record<string, string>;
    enabled: boolean;
};

/**
 * Daftar back-office POS: filter/pagination lewat `useCrudFilters` + query TanStack dengan
 * `queryKey` yang di-spread agar `invalidateQueries({ queryKey })` benar-benar menyegarkan tabel.
 */
export function usePosBackofficeList<T>({
    endpoint,
    queryKey,
    initialFilters,
    enabled,
}: PosBackofficeListOptions) {
    const queryClient = useQueryClient();
    const filtersState = useCrudFilters<FilterState>({ initialFilters });

    const query = useQuery<PosBackofficeListResponse<T>>({
        queryKey: [...queryKey, filtersState.pagination, filtersState.filters],
        queryFn: async () => {
            const { data } = await axios.get<PosBackofficeListResponse<T>>(
                endpoint,
                {
                    params: {
                        page: filtersState.pagination.page,
                        per_page: filtersState.pagination.per_page,
                        ...filtersState.filters,
                    },
                },
            );

            return data;
        },
        enabled,
    });

    return {
        ...filtersState,
        ...query,
        invalidate: () => {
            void queryClient.invalidateQueries({ queryKey });
        },
    };
}

function PosBranchFilterSelect({ label }: Readonly<{ label?: string }>) {
    const { t } = useTranslation();

    return (
        <AsyncSelect
            url="/api/branches"
            label={label}
            placeholder={t('page.pos_terminals.select_branch')}
        />
    );
}

export const POS_BRANCH_FILTER_FIELD: FieldDescriptor = {
    name: 'branch_id',
    label: { key: 'page.pos_terminals.branch', fallback: 'Branch' },
    component: <PosBranchFilterSelect />,
};

export type PosBackofficeListState<T> = {
    data?: PosBackofficeListResponse<T>;
    isLoading: boolean;
    isError: boolean;
    refetch: () => unknown;
    filters: FilterState;
    pagination: { page: number; per_page: number };
    handleFilterChange: (newFilters: Partial<FilterState>) => void;
    handleSearchChange: (search: string) => void;
    handlePageChange: (page: number) => void;
    handlePageSizeChange: (per_page: number) => void;
    resetFilters: () => void;
};

type PosBackofficeTableSectionProps<T> = {
    title: string;
    description: string;
    columns: ColumnDef<T>[];
    list: PosBackofficeListState<T>;
    filterFields: FieldDescriptor[];
    entityName: string;
    searchPlaceholder: string;
    onAdd?: () => void;
    onEdit?: (item: T) => void;
    onDelete?: (item: T) => void;
    onView?: (item: T) => void;
    getExtraActionItems?: (item: T) => ReactNode[];
    defaultColumnVisibility?: Record<string, boolean>;
};

/**
 * Kerangka tabel back-office POS bersama (PageHeader + DataTable + state error).
 * Tombol Export selalu disembunyikan (`exportEndpoint=""`) karena modul ini belum punya endpoint export.
 */
export function PosBackofficeTableSection<T>({
    title,
    description,
    columns,
    list,
    filterFields,
    entityName,
    searchPlaceholder,
    onAdd,
    onEdit,
    onDelete,
    onView,
    getExtraActionItems,
    defaultColumnVisibility,
}: Readonly<PosBackofficeTableSectionProps<T>>) {
    const { t } = useTranslation();
    const response = list.data;

    return (
        <div className="flex w-full min-w-0 flex-col gap-3 p-4 max-md:gap-0.5 max-md:px-2 max-md:py-1">
            <PageHeader title={title} description={description} />

            <DataTable<T>
                columns={columns}
                data={response?.data ?? []}
                pagination={{
                    page: response?.meta.current_page ?? 1,
                    per_page: response?.meta.per_page ?? 15,
                    total: response?.meta.total ?? 0,
                    last_page: response?.meta.last_page ?? 1,
                    from: response?.meta.from ?? 0,
                    to: response?.meta.to ?? 0,
                }}
                onPageChange={list.handlePageChange}
                onPageSizeChange={list.handlePageSizeChange}
                onSearchChange={list.handleSearchChange}
                filterValue={String(list.filters.search ?? '')}
                filters={list.filters}
                onFilterChange={list.handleFilterChange}
                onResetFilters={list.resetFilters}
                filterFields={filterFields}
                isLoading={list.isLoading}
                entityName={entityName}
                searchPlaceholder={searchPlaceholder}
                exportEndpoint=""
                defaultColumnVisibility={defaultColumnVisibility}
                emptyState={
                    list.isError ? (
                        <div className="flex flex-col items-center gap-2 py-6">
                            <p className="text-sm text-destructive-foreground">
                                {t('page.pos_common.load_failed')}
                            </p>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => void list.refetch()}
                            >
                                {t('page.pos_common.retry')}
                            </Button>
                        </div>
                    ) : undefined
                }
                onAdd={onAdd}
                onEdit={onEdit}
                onDelete={onDelete}
                onView={onView}
                getExtraActionItems={getExtraActionItems}
            />
        </div>
    );
}
