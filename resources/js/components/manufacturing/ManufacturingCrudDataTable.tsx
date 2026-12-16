'use client';

import { ManufacturingDataTable } from '@/components/manufacturing/ManufacturingDataTable';
import { ManufacturingErrorAlert } from '@/components/manufacturing/manufacturing-ui';
import type { ManufacturingListTable } from '@/components/manufacturing/useManufacturingList';
import { usePermissions } from '@/hooks/usePermissions';
import type { ManufacturingPaginatedResponse } from '@/types/manufacturing-advanced';
import type { ColumnDef } from '@tanstack/react-table';
import type { ReactNode } from 'react';

type ManufacturingCrudDataTableState<T> = {
    query: {
        data?: ManufacturingPaginatedResponse<T>;
        isLoading: boolean;
        isError: boolean;
        error: unknown;
        refetch: () => unknown;
    };
    table: ManufacturingListTable;
    openCreate: () => void;
    openEdit: (item: T) => void;
    setDeleting: (item: T | null) => void;
};

export function ManufacturingCrudDataTable<T extends { ulid: string }>({
    crud,
    columns,
    entityName,
    errorTitle,
    searchPlaceholder,
    permissionPrefix,
    onResetFilters,
    emptyState,
    hideSearch,
    mobileLayout,
    hideAdd = false,
}: Readonly<{
    crud: ManufacturingCrudDataTableState<T>;
    columns: ColumnDef<T>[];
    entityName: string;
    errorTitle: string;
    searchPlaceholder?: string;
    permissionPrefix: string;
    onResetFilters?: () => void;
    emptyState?: ReactNode;
    hideSearch?: boolean;
    mobileLayout?: 'cards' | 'table';
    hideAdd?: boolean;
}>) {
    const { can } = usePermissions();
    const { query, table, openCreate, openEdit, setDeleting } = crud;

    return (
        <>
            {query.isError ? (
                <ManufacturingErrorAlert
                    error={query.error}
                    onRetry={() => void query.refetch()}
                    title={errorTitle}
                />
            ) : null}

            <ManufacturingDataTable<T>
                columns={columns}
                data={query.data?.data ?? []}
                meta={query.data?.meta}
                table={table}
                isLoading={query.isLoading}
                entityName={entityName}
                onAdd={
                    !hideAdd && can(`${permissionPrefix}.create`)
                        ? openCreate
                        : undefined
                }
                onEdit={can(`${permissionPrefix}.edit`) ? openEdit : undefined}
                onDelete={
                    can(`${permissionPrefix}.delete`)
                        ? (record) => setDeleting(record)
                        : undefined
                }
                searchPlaceholder={searchPlaceholder}
                onResetFilters={onResetFilters}
                emptyState={emptyState}
                hideSearch={hideSearch}
                mobileLayout={mobileLayout}
            />
        </>
    );
}
