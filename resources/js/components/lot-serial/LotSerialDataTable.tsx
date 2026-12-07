'use client';

import { DataTable } from '@/components/common/DataTableCore';
import type { FieldDescriptor } from '@/components/common/filters';
import type { FilterState } from '@/hooks/useCrudFilters';
import type { useCrudPage } from '@/hooks/useCrudPage';
import { type ColumnDef } from '@tanstack/react-table';
import type { ReactNode } from 'react';
import { TraceSummary } from './TraceSummary';
import { TraceabilityTimelineDialog } from './TraceabilityTimelineDialog';

type CrudPage<T extends object> = ReturnType<
    typeof useCrudPage<T, unknown, FilterState>
>;

export interface LotSerialTraceable {
    ulid: string;
    status: string;
    product: { name: string } | null;
}

interface LotSerialDataTableProps<T extends LotSerialTraceable> {
    kind: 'lot' | 'serial';
    entityName: string;
    columns: ColumnDef<T>[];
    crud: Pick<
        CrudPage<T>,
        | 'data'
        | 'tablePagination'
        | 'handlePageChange'
        | 'handlePageSizeChange'
        | 'handleSearchChange'
        | 'isLoading'
        | 'filterValue'
        | 'filters'
        | 'handleFilterChange'
        | 'resetFilters'
    >;
    filterFields: FieldDescriptor[];
    defaultColumnVisibility: Record<string, boolean>;
    apiEndpoint: string;
    queryKeyPrefix: string;
    traceTarget: T | null;
    onTraceTargetChange: (item: T | null) => void;
    traceTitle: (item: T) => string;
    onAdd?: () => void;
    form: ReactNode;
}

export function LotSerialDataTable<T extends LotSerialTraceable>({
    kind,
    entityName,
    columns,
    crud,
    filterFields,
    defaultColumnVisibility,
    apiEndpoint,
    queryKeyPrefix,
    traceTarget,
    onTraceTargetChange,
    traceTitle,
    onAdd,
    form,
}: Readonly<LotSerialDataTableProps<T>>) {
    return (
        <>
            <DataTable<T>
                columns={columns}
                data={crud.data}
                pagination={crud.tablePagination}
                onPageChange={crud.handlePageChange}
                onPageSizeChange={crud.handlePageSizeChange}
                onSearchChange={crud.handleSearchChange}
                isLoading={crud.isLoading}
                filterValue={crud.filterValue}
                filters={
                    crud.filters as Record<string, string | number | undefined>
                }
                onFilterChange={(next) =>
                    crud.handleFilterChange(next as Partial<FilterState>)
                }
                onResetFilters={crud.resetFilters}
                filterFields={filterFields}
                defaultColumnVisibility={defaultColumnVisibility}
                exportEndpoint=""
                entityName={entityName}
                onAdd={onAdd}
            />
            {form}
            <TraceabilityTimelineDialog
                open={traceTarget !== null}
                onClose={() => onTraceTargetChange(null)}
                title={traceTarget ? traceTitle(traceTarget) : ''}
                endpoint={
                    traceTarget
                        ? `${apiEndpoint}/${traceTarget.ulid}/trace`
                        : null
                }
                queryKey={[queryKeyPrefix, traceTarget?.ulid ?? '']}
                renderSummary={() =>
                    traceTarget ? (
                        <TraceSummary
                            kind={kind}
                            productName={traceTarget.product?.name}
                            status={traceTarget.status}
                        />
                    ) : null
                }
            />
        </>
    );
}
