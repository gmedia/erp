'use client';

import { DataTable } from '@/components/common/DataTableCore';
import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import {
    createAsyncSelectFilterField,
    createBinaryStatusFilterField,
    createBranchFilterField,
    createTextFilterField,
    type FieldDescriptor,
} from '@/components/common/filters';
import { useTranslation } from '@/contexts/i18n-context';
import { useCrudPage } from '@/hooks/useCrudPage';
import { usePermissions } from '@/hooks/usePermissions';
import type { BomItem } from '@/types/manufacturing-bom';
import { useMemo, useState } from 'react';
import { createBomColumns, type BomPermissions } from './BomColumns';
import { BomExplodeDialog } from './BomExplodeDialog';
import { BomFormDialog } from './BomFormDialog';
import { BomVersionConfirmDialog } from './BomVersionConfirmDialog';
import {
    BOM_API_ENDPOINT,
    BOM_QUERY_KEY,
    findActiveVersion,
    findDisplayVersion,
    findLatestDraft,
} from './bom-helpers';
import { useBomVersionActions } from './useBomVersionActions';

function createFilterFields(): FieldDescriptor[] {
    return [
        createTextFilterField(
            'search',
            { key: 'column.search', fallback: 'Search' },
            {
                key: 'page.boms.search_placeholder',
                fallback: 'Search BOM code or name...',
            },
        ),
        createAsyncSelectFilterField(
            'finished_product_id',
            {
                key: 'page.boms.column.finished_product',
                fallback: 'Finished Product',
            },
            '/api/products',
            { key: 'page.boms.all_products', fallback: 'All products' },
        ),
        createBinaryStatusFilterField('is_active', undefined, '1', '0'),
        createBranchFilterField(),
    ];
}

export function BomsList() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const permissions = useMemo<BomPermissions>(
        () => ({
            canCreate: can('bom.create'),
            canEdit: can('bom.edit'),
            canDelete: can('bom.delete'),
        }),
        [can],
    );

    const crud = useCrudPage<BomItem, unknown>({
        entityName: 'BOM',
        toastEntityName: t('page.boms.entity_name'),
        apiEndpoint: BOM_API_ENDPOINT,
        queryKey: BOM_QUERY_KEY,
        identifierKey: 'ulid',
        initialFilters: {
            search: '',
            finished_product_id: '',
            is_active: '',
            branch_id: '',
        },
        initialPagination: { page: 1, per_page: 15 },
    });

    const actions = useBomVersionActions();
    const [formOpen, setFormOpen] = useState(false);
    const [editing, setEditing] = useState<BomItem | null>(null);
    const [explodeUlid, setExplodeUlid] = useState<string | null>(null);
    // Diturunkan dari data terbaru agar versi/status di dialog tidak basi setelah aksi.
    const explodeBom = useMemo(
        () =>
            explodeUlid === null
                ? null
                : (crud.data.find((row) => row.ulid === explodeUlid) ?? null),
        [crud.data, explodeUlid],
    );

    const columns = useMemo(
        () =>
            createBomColumns({
                ...permissions,
                onView: (bom) => setExplodeUlid(bom.ulid),
                onEdit: (bom) => {
                    setEditing(bom);
                    setFormOpen(true);
                },
                onDelete: crud.handleDelete,
                onClone: (bom) => {
                    const source = findDisplayVersion(bom);
                    if (source) {
                        void actions.run('clone', bom, source);
                    }
                },
                onConfirm: (action, bom) => {
                    const version =
                        action === 'activate'
                            ? findLatestDraft(bom)
                            : findActiveVersion(bom);
                    if (version) {
                        actions.request(action, bom, version);
                    }
                },
            }),
        [permissions, crud.handleDelete, actions],
    );
    const filterFields = useMemo(() => createFilterFields(), []);

    return (
        <>
            <DataTable<BomItem>
                columns={columns}
                data={crud.data}
                pagination={crud.tablePagination}
                onPageChange={crud.handlePageChange}
                onPageSizeChange={crud.handlePageSizeChange}
                onSearchChange={crud.handleSearchChange}
                isLoading={crud.isLoading}
                filterValue={crud.filterValue}
                filters={crud.filters}
                onFilterChange={(next) =>
                    crud.handleFilterChange(
                        next as Partial<typeof crud.filters>,
                    )
                }
                onResetFilters={crud.resetFilters}
                filterFields={filterFields}
                exportEndpoint=""
                entityName={t('page.boms.entity_name')}
                searchPlaceholder={t('page.boms.search_placeholder')}
                onAdd={
                    permissions.canCreate
                        ? () => {
                              setEditing(null);
                              setFormOpen(true);
                          }
                        : undefined
                }
            />

            <BomFormDialog
                open={formOpen}
                entity={editing}
                onOpenChange={(next) => {
                    setFormOpen(next);
                    if (!next) setEditing(null);
                }}
            />

            <BomExplodeDialog
                bom={explodeBom}
                actions={actions}
                canCreate={permissions.canCreate}
                canEdit={permissions.canEdit}
                onClose={() => setExplodeUlid(null)}
            />

            <BomVersionConfirmDialog actions={actions} />

            <DeleteConfirmationDialog
                open={crud.itemToDelete !== null && permissions.canDelete}
                onOpenChange={(next) => {
                    if (!next) crud.handleDeleteCancel();
                }}
                item={crud.itemToDelete}
                onConfirm={crud.handleDeleteConfirm}
                isLoading={crud.isDeleting}
                getDeleteMessage={(item) => `${item.code} - ${item.name}`}
                title={t('page.boms.delete_title')}
            />
        </>
    );
}
