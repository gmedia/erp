'use client';

import { DataTable } from '@/components/common/DataTableCore';
import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import { PageBanner } from '@/components/common/PageBanner';
import { useFinanceList } from '@/components/finance/useFinanceList';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { useTranslation } from '@/contexts/i18n-context';
import { useFormDialogState } from '@/hooks/useEntityFormDialog';
import { usePermissions } from '@/hooks/usePermissions';
import axios from '@/lib/axios';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useMemo, useState } from 'react';
import { toast } from 'sonner';
import { autoDocRuleColumns } from './AutoDocRuleColumns';
import { MirrorDialog, type MirrorKind } from './MirrorDialog';
import { RuleFormDialog } from './RuleFormDialog';
import {
    AUTO_DOC_RULES_ENDPOINT,
    AUTO_DOC_RULES_QUERY_KEY,
    serverErrorMessage,
    type AutoDocRule,
} from './types';

interface MirrorTarget {
    rule: AutoDocRule;
    kind: MirrorKind;
}

export function RulesTab() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();
    const formDialog = useFormDialogState<AutoDocRule>();
    const [mirrorTarget, setMirrorTarget] = useState<MirrorTarget | null>(null);
    const [ruleToDelete, setRuleToDelete] = useState<AutoDocRule | null>(null);

    const canCreate = can('intercompany_transaction.create');
    const canEdit = can('intercompany_transaction.edit');
    const canDelete = can('intercompany_transaction.delete');

    const { table, query, filters, pagination, rows, applyFilters, reset } =
        useFinanceList<AutoDocRule>({
            endpoint: AUTO_DOC_RULES_ENDPOINT,
            queryKey: AUTO_DOC_RULES_QUERY_KEY,
            params: {},
        });

    const columns = useMemo(() => autoDocRuleColumns, []);

    const deleteMutation = useMutation({
        mutationFn: (ulid: string) =>
            axios.delete(`${AUTO_DOC_RULES_ENDPOINT}/${ulid}`),
        onSuccess: async () => {
            await queryClient.invalidateQueries({
                queryKey: AUTO_DOC_RULES_QUERY_KEY,
            });
            toast.success(t('intercompany_auto_docs.toast.rule_deleted'));
            setRuleToDelete(null);
        },
        onError: (error) => {
            toast.error(
                serverErrorMessage(
                    error,
                    t('intercompany_auto_docs.toast.delete_failed'),
                ),
            );
        },
    });

    return (
        <>
            {query.isError ? (
                <PageBanner
                    tone="destructive"
                    title={t('intercompany_auto_docs.load_error')}
                />
            ) : null}
            <DataTable<AutoDocRule>
                columns={columns}
                data={rows}
                pagination={pagination}
                onPageChange={table.setPage}
                onPageSizeChange={table.onPageSizeChange}
                onSearchChange={table.onSearchChange}
                isLoading={query.isLoading}
                filterValue={table.search}
                filters={filters}
                onFilterChange={applyFilters}
                onResetFilters={reset}
                searchPlaceholder={t(
                    'intercompany_auto_docs.search_placeholder',
                )}
                entityName={t('intercompany_auto_docs.tab.rules')}
                emptyState={t('intercompany_auto_docs.rules.empty')}
                onAdd={canCreate ? formDialog.openAdd : undefined}
                onEdit={canEdit ? formDialog.openEdit : undefined}
                onDelete={
                    canDelete
                        ? (rule: AutoDocRule) => setRuleToDelete(rule)
                        : undefined
                }
                canEdit={() => canEdit}
                canDelete={() => canDelete}
                getExtraActionItems={(rule) => [
                    <DropdownMenuItem
                        key="mirror-po"
                        disabled={
                            !rule.is_enabled || !rule.auto_generate_so_from_po
                        }
                        onClick={() => setMirrorTarget({ rule, kind: 'po' })}
                    >
                        {t('intercompany_auto_docs.action.mirror_po')}
                    </DropdownMenuItem>,
                    <DropdownMenuItem
                        key="mirror-invoice"
                        disabled={
                            !rule.is_enabled ||
                            !rule.auto_generate_bill_from_invoice
                        }
                        onClick={() =>
                            setMirrorTarget({ rule, kind: 'invoice' })
                        }
                    >
                        {t('intercompany_auto_docs.action.mirror_invoice')}
                    </DropdownMenuItem>,
                ]}
            />

            <RuleFormDialog
                open={formDialog.open}
                onOpenChange={formDialog.onOpenChange}
                entity={formDialog.entity}
            />

            {mirrorTarget ? (
                <MirrorDialog
                    key={`${mirrorTarget.kind}-${mirrorTarget.rule.ulid}`}
                    rule={mirrorTarget.rule}
                    kind={mirrorTarget.kind}
                    onClose={() => setMirrorTarget(null)}
                />
            ) : null}

            <DeleteConfirmationDialog
                open={ruleToDelete !== null}
                onOpenChange={(next) => {
                    if (!next) {
                        setRuleToDelete(null);
                    }
                }}
                item={ruleToDelete}
                onConfirm={() => {
                    if (ruleToDelete) {
                        deleteMutation.mutate(ruleToDelete.ulid);
                    }
                }}
                isLoading={deleteMutation.isPending}
                title={t('intercompany_auto_docs.delete.title')}
                getDeleteMessage={(rule) =>
                    t('intercompany_auto_docs.delete.message', {
                        buyer: rule.buyer_company?.name ?? '—',
                        seller: rule.seller_company?.name ?? '—',
                    })
                }
            />
        </>
    );
}
