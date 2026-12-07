'use client';

import { DataTable } from '@/components/common/DataTableCore';
import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import {
    createSelectFilterField,
    type FieldDescriptor,
} from '@/components/common/filters';
import { useAuth } from '@/contexts/auth-context';
import { useTranslation } from '@/contexts/i18n-context';
import { useCrudPage } from '@/hooks/useCrudPage';
import { usePermissions } from '@/hooks/usePermissions';
import {
    type CashFlowForecastAdjustment,
    type ForecastScenario,
} from '@/types/cash-flow-forecast';
import { translateOr } from '@/utils/i18nFallback';
import { type CashFlowForecastAdjustmentFormData } from '@/utils/schemas';
import { useCallback, useMemo } from 'react';
import { createAdjustmentColumns } from './CashFlowForecastAdjustmentColumns';
import { CashFlowForecastAdjustmentFormDialog } from './CashFlowForecastAdjustmentFormDialog';
import { FORECAST_SCENARIOS, forecastOptions } from './cashFlowForecastOptions';

const API_ENDPOINT = '/api/cash-flow-forecast-adjustments';
const QUERY_KEY = ['cash-flow-forecast-adjustments'];

type AdjustmentFilters = { search: string; scenario: string };

function createFilterFields(): FieldDescriptor[] {
    return [
        createSelectFilterField(
            'scenario',
            { key: 'cash_flow_forecast.form.scenario', fallback: 'Scenario' },
            forecastOptions('scenario', FORECAST_SCENARIOS),
            {
                key: 'cash_flow_forecast.all_scenarios',
                fallback: 'All scenarios',
            },
        ),
    ];
}

/**
 * Tab Penyesuaian Manual proyeksi arus kas. Daftar `useCrudPage` (15 baris/halaman),
 * seluruh URL mutasi memakai ULID (`identifierKey: 'ulid'`, Rule 10).
 */
export function CashFlowForecastAdjustmentsTab({
    defaultScenario,
    onChanged,
}: Readonly<{
    defaultScenario: ForecastScenario;
    /** Dipanggil setelah data penyesuaian berubah agar proyeksi dihitung ulang. */
    onChanged?: () => void;
}>) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const { employee } = useAuth();
    const canCreate = can('cash_flow_forecast_report.create');
    const canEdit = can('cash_flow_forecast_report.edit');
    const canDelete = can('cash_flow_forecast_report.delete');
    const canPickGlobal = can('view_all_branches');
    const ownBranchId =
        employee?.current_employment?.branch_id ?? employee?.branch_id ?? null;
    const lockedBranchId = canPickGlobal ? null : ownBranchId;

    const crud = useCrudPage<
        CashFlowForecastAdjustment,
        CashFlowForecastAdjustmentFormData,
        AdjustmentFilters
    >({
        entityName: 'Cash Flow Adjustment',
        toastEntityName: translateOr(
            t,
            'cash_flow_forecast.adjustment_entity',
            'Adjustment',
        ),
        apiEndpoint: API_ENDPOINT,
        queryKey: QUERY_KEY,
        identifierKey: 'ulid',
        initialFilters: { search: '', scenario: '' },
        initialPagination: { page: 1, per_page: 15 },
        onCreateSuccess: onChanged,
        onUpdateSuccess: onChanged,
        onDeleteSuccess: onChanged,
    });

    // Penyesuaian global (branch_id null) hanya boleh diubah pengguna lintas cabang; selain itu backend 403.
    const canMutateRow = useCallback(
        (item: CashFlowForecastAdjustment) =>
            canPickGlobal || item.branch_id !== null,
        [canPickGlobal],
    );

    const columns = useMemo(
        () =>
            createAdjustmentColumns({
                canEdit: (item) => canEdit && canMutateRow(item),
                canDelete: (item) => canDelete && canMutateRow(item),
                onEdit: crud.handleEdit,
                onDelete: crud.handleDelete,
            }),
        [canEdit, canDelete, canMutateRow, crud.handleEdit, crud.handleDelete],
    );
    const filterFields = useMemo(() => createFilterFields(), []);

    return (
        <>
            <DataTable<CashFlowForecastAdjustment>
                columns={columns}
                data={crud.data}
                pagination={crud.tablePagination}
                onPageChange={crud.handlePageChange}
                onPageSizeChange={crud.handlePageSizeChange}
                onSearchChange={crud.handleSearchChange}
                isLoading={crud.isLoading}
                filterValue={crud.filterValue}
                filters={crud.filters}
                onFilterChange={crud.handleFilterChange}
                onResetFilters={crud.resetFilters}
                filterFields={filterFields}
                exportEndpoint=""
                searchPlaceholder={translateOr(
                    t,
                    'cash_flow_forecast.search_placeholder',
                    'Search adjustments...',
                )}
                entityName={translateOr(
                    t,
                    'cash_flow_forecast.adjustment_entity',
                    'Adjustment',
                )}
                onAdd={canCreate ? crud.handleAdd : undefined}
            />
            <CashFlowForecastAdjustmentFormDialog
                open={crud.isFormOpen}
                onOpenChange={crud.handleFormClose}
                entity={crud.selectedItem}
                onSubmit={crud.handleFormSubmit}
                isLoading={crud.isCreating || crud.isUpdating}
                canPickGlobal={canPickGlobal}
                lockedBranchId={lockedBranchId}
                defaultScenario={defaultScenario}
            />
            <DeleteConfirmationDialog
                open={crud.itemToDelete !== null}
                onOpenChange={(next) => {
                    if (!next) crud.handleDeleteCancel();
                }}
                item={crud.itemToDelete}
                onConfirm={crud.handleDeleteConfirm}
                isLoading={crud.isDeleting}
                getDeleteMessage={(item) =>
                    translateOr(
                        t,
                        'cash_flow_forecast.delete_message',
                        `This will permanently delete the adjustment "${item.description}".`,
                        { name: item.description },
                    )
                }
            />
        </>
    );
}
