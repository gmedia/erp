'use client';

import type { ColumnDef } from '@tanstack/react-table';
import { Plus } from 'lucide-react';
import type { ReactNode } from 'react';

import { Button } from '@/components/ui/button';
import type { PaginatedResponse } from '@/components/wms/wms-types';

import { RecruitmentDataTable } from './RecruitmentDataTable';
import { RecruitmentPageShell } from './RecruitmentPageShell';
import { RecruitmentQueryError } from './RecruitmentQueryError';
import type { RecruitmentSection } from './RecruitmentTabs';

type RecruitmentListQuery<T> = {
    data?: PaginatedResponse<T>;
    isLoading: boolean;
    isError: boolean;
    isFetching: boolean;
    error: unknown;
    refetch: () => unknown;
};

type RecruitmentListTable = {
    setPage: (page: number) => void;
    onPageSizeChange: (size: number) => void;
    onSearchChange: (value: string) => void;
    search: string;
    resetSearch: () => void;
};

type RecruitmentListPageProps<T> = Readonly<{
    active: RecruitmentSection;
    title: string;
    description: string;
    addLabel: string;
    canCreate: boolean;
    onAdd: () => void;
    list: RecruitmentListQuery<T>;
    columns: ColumnDef<T>[];
    table: RecruitmentListTable;
    emptyState: string;
    entityName: string;
    getExtraActionItems?: (item: T) => ReactNode[];
    children?: ReactNode;
}>;

export function RecruitmentListPage<T>({
    active,
    title,
    description,
    addLabel,
    canCreate,
    onAdd,
    list,
    columns,
    table,
    emptyState,
    entityName,
    getExtraActionItems,
    children,
}: RecruitmentListPageProps<T>) {
    return (
        <RecruitmentPageShell
            active={active}
            title={title}
            description={description}
            action={
                <Button onClick={onAdd} disabled={!canCreate}>
                    <Plus className="size-3.5" />
                    {addLabel}
                </Button>
            }
        >
            {list.isError ? (
                <RecruitmentQueryError
                    error={list.error}
                    onRetry={() => void list.refetch()}
                    isRetrying={list.isFetching}
                />
            ) : (
                <RecruitmentDataTable<T>
                    columns={columns}
                    rows={list.data?.data ?? []}
                    meta={list.data?.meta}
                    table={table}
                    isLoading={list.isLoading}
                    emptyState={emptyState}
                    entityName={entityName}
                    getExtraActionItems={getExtraActionItems}
                />
            )}

            {children}
        </RecruitmentPageShell>
    );
}
