'use client';

import { DataTable } from '@/components/common/DataTableCore';
import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import {
    createSelectFilterField,
    createTextFilterField,
    type FieldDescriptor,
} from '@/components/common/filters';
import {
    StatusActionDialog,
    type StatusActionConfig,
} from '@/components/common/StatusActionDialog';
import { FX_REVALUATION_STATUS_OPTIONS } from '@/components/fx/fx-helpers';
import { useTranslation } from '@/contexts/i18n-context';
import { useCrudPage } from '@/hooks/useCrudPage';
import { usePermissions } from '@/hooks/usePermissions';
import axiosInstance from '@/lib/axios';
import { handleApiError } from '@/utils/errorHandling';
import { useQueryClient } from '@tanstack/react-query';
import { useMemo, useState } from 'react';
import {
    canDeleteRevaluation,
    canPostRevaluation,
    canReverseRevaluation,
} from './fx-revaluation-guards';
import {
    createFxRevaluationColumns,
    type FxRevaluation,
} from './FxRevaluationColumns';
import { FxRevaluationCreateDialog } from './FxRevaluationCreateDialog';
import { FxRevaluationDetailDialog } from './FxRevaluationDetailDialog';
import { FxRevaluationReverseDialog } from './FxRevaluationReverseDialog';

const API_ENDPOINT = '/api/fx-revaluations';
const QUERY_KEY = ['fx-revaluations'];
const DEFAULT_COLUMN_VISIBILITY = { branch: false };

function createFilterFields(): FieldDescriptor[] {
    return [
        createTextFilterField(
            'search',
            { key: 'column.search', fallback: 'Search' },
            {
                key: 'fx.revaluation.search_placeholder',
                fallback: 'Search revaluation number...',
            },
        ),
        createSelectFilterField(
            'status',
            { key: 'fx.column.status', fallback: 'Status' },
            [...FX_REVALUATION_STATUS_OPTIONS],
            { key: 'fx.all_statuses', fallback: 'All statuses' },
        ),
    ];
}

export function FxRevaluationsTab() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();
    const canCreate = can('fx_revaluation.create');

    const crud = useCrudPage<FxRevaluation, unknown>({
        entityName: 'FX Revaluation',
        apiEndpoint: API_ENDPOINT,
        queryKey: QUERY_KEY,
        identifierKey: 'ulid',
        initialFilters: { search: '', status: '', date_from: '', date_to: '' },
        loadDetailOnEdit: false,
    });

    const [createOpen, setCreateOpen] = useState(false);
    const [detailUlid, setDetailUlid] = useState<string | null>(null);
    const [postTarget, setPostTarget] = useState<FxRevaluation | null>(null);
    const [reverseTarget, setReverseTarget] = useState<FxRevaluation | null>(
        null,
    );
    const [deleteTarget, setDeleteTarget] = useState<FxRevaluation | null>(
        null,
    );
    const [busy, setBusy] = useState(false);

    const postConfig: StatusActionConfig<'post'> | undefined = postTarget
        ? {
              action: 'post',
              label: t('fx.action.post'),
              title: t('fx.revaluation.post_title'),
              description: t('fx.revaluation.post_description'),
              confirmLabel: t('fx.action.post'),
          }
        : undefined;

    const runAction = async (
        fn: () => Promise<unknown>,
        failedKey: string,
        beforeInvalidate?: () => void,
    ) => {
        setBusy(true);
        try {
            await fn();
            beforeInvalidate?.();
            await queryClient.invalidateQueries({ queryKey: QUERY_KEY });
            return true;
        } catch (error: unknown) {
            handleApiError(error, t(failedKey));
            return false;
        } finally {
            setBusy(false);
        }
    };

    const confirmPost = async () => {
        if (!postTarget) {
            return;
        }
        const ok = await runAction(
            () => axiosInstance.post(`${API_ENDPOINT}/${postTarget.ulid}/post`),
            'fx.revaluation.post_failed',
        );
        if (ok) {
            setPostTarget(null);
        }
    };

    const confirmDelete = async () => {
        if (!deleteTarget) {
            return;
        }
        const target = deleteTarget;
        const ok = await runAction(
            () => axiosInstance.delete(`${API_ENDPOINT}/${target.ulid}`),
            'fx.revaluation.delete_failed',
            () => {
                queryClient.removeQueries({
                    queryKey: ['fx-revaluations', target.ulid],
                });
            },
        );
        if (ok) {
            setDeleteTarget(null);
        }
    };

    const columns = useMemo(
        () =>
            createFxRevaluationColumns({
                onView: (item) => setDetailUlid(item.ulid),
                onPost: setPostTarget,
                onReverse: setReverseTarget,
                onDelete: setDeleteTarget,
                canPost: (item) => canPostRevaluation(item, can),
                canReverse: (item) => canReverseRevaluation(item, can),
                canDelete: (item) => canDeleteRevaluation(item, can),
            }),
        [can],
    );

    const filterFields = useMemo(() => createFilterFields(), []);

    return (
        <>
            <DataTable<FxRevaluation>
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
                    crud.handleFilterChange(
                        next as Partial<typeof crud.filters>,
                    )
                }
                onResetFilters={crud.resetFilters}
                filterFields={filterFields}
                defaultColumnVisibility={DEFAULT_COLUMN_VISIBILITY}
                exportEndpoint=""
                entityName="FX Revaluation"
                onAdd={canCreate ? () => setCreateOpen(true) : undefined}
            />

            <FxRevaluationCreateDialog
                open={createOpen}
                onOpenChange={setCreateOpen}
            />

            <FxRevaluationDetailDialog
                open={detailUlid !== null}
                ulid={detailUlid}
                onClose={() => setDetailUlid(null)}
                onPost={(item) => {
                    setDetailUlid(null);
                    setPostTarget(item);
                }}
                onReverse={(item) => {
                    setDetailUlid(null);
                    setReverseTarget(item);
                }}
            />

            <StatusActionDialog
                config={postConfig}
                processing={busy}
                processingLabel={t('common.saving')}
                onConfirm={confirmPost}
                onCancel={() => setPostTarget(null)}
            />

            {reverseTarget && (
                <FxRevaluationReverseDialog
                    key={reverseTarget.ulid}
                    item={reverseTarget}
                    onClose={() => setReverseTarget(null)}
                />
            )}

            <DeleteConfirmationDialog
                open={deleteTarget !== null}
                onOpenChange={(next) => {
                    if (!next) setDeleteTarget(null);
                }}
                item={deleteTarget}
                onConfirm={confirmDelete}
                isLoading={busy}
                getDeleteMessage={(item) => item.revaluation_number}
                title={t('fx.revaluation.delete_title')}
            />
        </>
    );
}
