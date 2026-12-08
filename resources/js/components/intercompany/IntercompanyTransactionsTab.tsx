'use client';

import {
    createAsyncSelectFilterField,
    createSelectFilterField,
    createTextFilterField,
    type FieldDescriptor,
} from '@/components/common/filters';
import {
    OvertimeDataTable,
    OvertimeDeleteDialog,
} from '@/components/hr-overtime/OvertimeCrudParts';
import { useFormDialogState } from '@/components/hr-overtime/useOvertimeFormDialog';
import { useTranslation } from '@/contexts/i18n-context';
import { useCrudPage } from '@/hooks/useCrudPage';
import { usePermissions } from '@/hooks/usePermissions';
import { useMemo, useState } from 'react';
import {
    INTERCOMPANY_STATUS_OPTIONS,
    INTERCOMPANY_TX_ENDPOINT,
    INTERCOMPANY_TX_QUERY_KEY,
    INTERCOMPANY_TYPE_OPTIONS,
    resolveIntercompanyActions,
    type IntercompanyPermissions,
    type IntercompanyTransactionItem,
} from './intercompany-helpers';
import { IntercompanyReverseDialog } from './IntercompanyReverseDialog';
import { IntercompanyStatusActionDialog } from './IntercompanyStatusActionDialog';
import {
    createIntercompanyTransactionColumns,
    createIntercompanyWorkflowItems,
} from './IntercompanyTransactionColumns';
import { IntercompanyTransactionFormDialog } from './IntercompanyTransactionFormDialog';
import { useIntercompanyWorkflow } from './useIntercompanyWorkflow';

function createFilterFields(canListCompanies: boolean): FieldDescriptor[] {
    const companyFilters = canListCompanies
        ? [
              createAsyncSelectFilterField(
                  'source_company_id',
                  {
                      key: 'page.intercompany.form.source_company',
                      fallback: 'Source company',
                  },
                  '/api/companies',
                  {
                      key: 'page.intercompany.all_companies',
                      fallback: 'All companies',
                  },
              ),
              createAsyncSelectFilterField(
                  'target_company_id',
                  {
                      key: 'page.intercompany.form.target_company',
                      fallback: 'Target company',
                  },
                  '/api/companies',
                  {
                      key: 'page.intercompany.all_companies',
                      fallback: 'All companies',
                  },
              ),
          ]
        : [];

    return [
        createTextFilterField(
            'search',
            { key: 'column.search', fallback: 'Search' },
            {
                key: 'page.intercompany.search_placeholder',
                fallback: 'Search transaction number or reference...',
            },
        ),
        createSelectFilterField(
            'status',
            { key: 'page.intercompany.column.status', fallback: 'Status' },
            [...INTERCOMPANY_STATUS_OPTIONS],
            {
                key: 'page.intercompany.all_statuses',
                fallback: 'All statuses',
            },
        ),
        createSelectFilterField(
            'transaction_type',
            { key: 'page.intercompany.column.type', fallback: 'Type' },
            [...INTERCOMPANY_TYPE_OPTIONS],
            { key: 'page.intercompany.all_types', fallback: 'All types' },
        ),
        ...companyFilters,
    ];
}

export function IntercompanyTransactionsTab() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const canListCompanies = can('company');
    // Form memuat dropdown perusahaan, mata uang, dan akun; tanpa izin modul tersebut tombol Tambah/Ubah disembunyikan.
    const canLookup = canListCompanies && can('currency') && can('account');
    const canCreate = can('intercompany_transaction.create');
    const canEdit = can('intercompany_transaction.edit');
    const canDeleteItem = can('intercompany_transaction.delete');
    const canApprove = can('intercompany_transaction.approve');
    const canPost = can('intercompany_transaction.post');
    const canReverse = can('intercompany_transaction.reverse');
    const permissions = useMemo<IntercompanyPermissions>(
        () => ({
            canCreate,
            canEdit,
            canDelete: canDeleteItem,
            canApprove,
            canPost,
            canReverse,
            canLookup,
        }),
        [
            canCreate,
            canEdit,
            canDeleteItem,
            canApprove,
            canPost,
            canReverse,
            canLookup,
        ],
    );

    const crud = useCrudPage<IntercompanyTransactionItem, unknown>({
        entityName: 'Intercompany Transaction',
        apiEndpoint: INTERCOMPANY_TX_ENDPOINT,
        queryKey: INTERCOMPANY_TX_QUERY_KEY,
        identifierKey: 'ulid',
        loadDetailOnEdit: false,
        initialFilters: {
            search: '',
            status: '',
            transaction_type: '',
            source_company_id: '',
            target_company_id: '',
        },
        initialPagination: { page: 1, per_page: 15 },
    });

    const workflow = useIntercompanyWorkflow();
    const dialog = useFormDialogState<IntercompanyTransactionItem>();
    const [reverseItem, setReverseItem] =
        useState<IntercompanyTransactionItem | null>(null);

    const columns = useMemo(() => createIntercompanyTransactionColumns(), []);

    const rowActions = useMemo(
        () => ({
            ...permissions,
            onEdit: dialog.openEdit,
            onDelete: crud.handleDelete,
            onAction: workflow.request,
            onReverse: setReverseItem,
        }),
        [crud.handleDelete, dialog.openEdit, workflow.request, permissions],
    );

    const filterFields = useMemo(
        () => createFilterFields(canListCompanies),
        [canListCompanies],
    );

    return (
        <>
            <OvertimeDataTable<IntercompanyTransactionItem>
                crud={crud}
                columns={columns}
                filterFields={filterFields}
                entityName={t('page.intercompany.entity_name')}
                searchPlaceholder={t('page.intercompany.search_placeholder')}
                onAdd={canCreate && canLookup ? dialog.openAdd : undefined}
                onEdit={dialog.openEdit}
                onDelete={crud.handleDelete}
                canEdit={(item) =>
                    resolveIntercompanyActions(item, permissions).edit
                }
                canDelete={(item) =>
                    resolveIntercompanyActions(item, permissions).delete
                }
                getExtraActionItems={(item) =>
                    createIntercompanyWorkflowItems(item, rowActions, t)
                }
            />

            <IntercompanyTransactionFormDialog
                open={dialog.open}
                onOpenChange={dialog.onOpenChange}
                entity={dialog.entity}
            />

            <IntercompanyReverseDialog
                item={reverseItem}
                workflow={workflow}
                onClose={() => setReverseItem(null)}
            />

            <IntercompanyStatusActionDialog workflow={workflow} />

            <OvertimeDeleteDialog
                crud={crud}
                canDelete={canDeleteItem}
                title={t('page.intercompany.delete_title')}
                getDeleteMessage={(item) => item.transaction_number}
            />
        </>
    );
}
