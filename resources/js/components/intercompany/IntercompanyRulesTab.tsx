'use client';

import {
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
import { useMemo } from 'react';
import {
    INTERCOMPANY_RULE_ENDPOINT,
    INTERCOMPANY_RULE_QUERY_KEY,
    INTERCOMPANY_RULE_TYPE_OPTIONS,
    type IntercompanyRuleItem,
} from './intercompany-helpers';
import { createIntercompanyRuleColumns } from './IntercompanyRuleColumns';
import { IntercompanyRuleFormDialog } from './IntercompanyRuleFormDialog';

function createFilterFields(): FieldDescriptor[] {
    return [
        createTextFilterField(
            'search',
            { key: 'column.search', fallback: 'Search' },
            {
                key: 'page.intercompany.rule.search_placeholder',
                fallback: 'Search rule name or account code...',
            },
        ),
        createSelectFilterField(
            'rule_type',
            {
                key: 'page.intercompany.rule.rule_type',
                fallback: 'Rule type',
            },
            [...INTERCOMPANY_RULE_TYPE_OPTIONS],
            {
                key: 'page.intercompany.rule.all_types',
                fallback: 'All rule types',
            },
        ),
    ];
}

export function IntercompanyRulesTab() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    // Aturan eliminasi bersifat global: backend menolak tulis tanpa `view_all_companies` (403).
    const canWriteGlobal = can('view_all_companies');
    const canCreate = canWriteGlobal && can('intercompany_transaction.create');
    const canEdit = canWriteGlobal && can('intercompany_transaction.edit');
    const canDeleteItem =
        canWriteGlobal && can('intercompany_transaction.delete');

    const crud = useCrudPage<IntercompanyRuleItem, unknown>({
        entityName: 'Intercompany Elimination Rule',
        apiEndpoint: INTERCOMPANY_RULE_ENDPOINT,
        queryKey: INTERCOMPANY_RULE_QUERY_KEY,
        identifierKey: 'ulid',
        loadDetailOnEdit: false,
        initialFilters: { search: '', rule_type: '' },
        initialPagination: { page: 1, per_page: 15 },
    });

    const dialog = useFormDialogState<IntercompanyRuleItem>();

    const columns = useMemo(() => createIntercompanyRuleColumns(), []);
    const filterFields = useMemo(() => createFilterFields(), []);

    return (
        <>
            <OvertimeDataTable<IntercompanyRuleItem>
                crud={crud}
                columns={columns}
                filterFields={filterFields}
                entityName={t('page.intercompany.rule.entity_name')}
                searchPlaceholder={t(
                    'page.intercompany.rule.search_placeholder',
                )}
                onAdd={canCreate ? dialog.openAdd : undefined}
                onEdit={dialog.openEdit}
                onDelete={crud.handleDelete}
                canEdit={() => canEdit}
                canDelete={() => canDeleteItem}
            />

            <IntercompanyRuleFormDialog
                open={dialog.open}
                onOpenChange={dialog.onOpenChange}
                entity={dialog.entity}
            />

            <OvertimeDeleteDialog
                crud={crud}
                canDelete={canDeleteItem}
                title={t('page.intercompany.rule.delete_title')}
                getDeleteMessage={(item) => item.name}
            />
        </>
    );
}
