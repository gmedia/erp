'use client';

import { DataTable } from '@/components/common/DataTableCore';
import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import {
    createSimpleEntityFilterFields,
    type FieldDescriptor,
} from '@/components/common/filters';
import { PageHeader } from '@/components/common/PageHeader';
import { StatusText } from '@/components/common/StatusBadgeLabel';
import { LabelText } from '@/components/common/TranslatedText';
import { TaxInvoiceActionDialog } from '@/components/tax/TaxInvoiceActionDialog';
import { TaxInvoiceDetailDialog } from '@/components/tax/TaxInvoiceDetailDialog';
import { TaxInvoiceFormDialog } from '@/components/tax/TaxInvoiceFormDialog';
import {
    taxPeriodFilterFields,
    withoutEmptyTaxPeriod,
} from '@/components/tax/taxPeriodOptions';
import {
    TaxSummaryCards,
    type TaxSummaryItem,
} from '@/components/tax/TaxSummaryCards';
import { Badge } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/i18n-context';
import { useCrudPage } from '@/hooks/useCrudPage';
import { usePermissions } from '@/hooks/usePermissions';
import { useTaxInvoiceActions } from '@/hooks/useTaxInvoiceActions';
import AppLayout from '@/layouts/app-layout';
import { statusBadgeVariant } from '@/lib/status-badge';
import {
    type NotaReturFormData,
    type ReplaceTaxInvoiceFormData,
    type TaxInvoice,
    type TaxInvoiceFormData,
} from '@/types/tax';
import {
    createActionsColumn,
    createDateColumn,
    createTextColumn,
} from '@/utils/columns';
import { translateOr } from '@/utils/i18nFallback';
import { type ColumnDef } from '@tanstack/react-table';
import { FileText } from 'lucide-react';
import { useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';

const ENDPOINT = '/api/tax-invoices';
const QUERY_KEY = ['tax-invoices'];

type ActionMode = 'replace' | 'nota_retur';

function TaxInvoiceStatusBadge({
    status,
}: Readonly<{ status: TaxInvoice['status'] }>) {
    return (
        <Badge variant={statusBadgeVariant(status)}>
            <StatusText status={status} />
        </Badge>
    );
}

export default function TaxInvoicesPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const canCreate = can('tax_report.create');
    const canEdit = can('tax_report.edit');
    const canDelete = can('tax_report.delete');

    const [detailTarget, setDetailTarget] = useState<TaxInvoice | null>(null);
    const [actionTarget, setActionTarget] = useState<{
        mode: ActionMode;
        invoice: TaxInvoice;
    } | null>(null);

    const crud = useCrudPage<TaxInvoice, TaxInvoiceFormData>({
        entityName: 'Tax Invoice',
        toastEntityName: t('page.tax_invoices.title'),
        apiEndpoint: ENDPOINT,
        queryKey: QUERY_KEY,
        identifierKey: 'ulid',
        loadDetailOnEdit: true,
        initialFilters: { search: '' },
        getDeleteMessage: (invoice) =>
            translateOr(
                t,
                'tax_invoices.delete_message',
                `This action cannot be undone. This will permanently delete ${invoice.tax_invoice_number}.`,
                { number: invoice.tax_invoice_number },
            ),
    });

    const actions = useTaxInvoiceActions(() => {
        setActionTarget(null);
        setDetailTarget(null);
    });

    const pageTitle = t('page.tax_invoices.title');
    const description = t('page.tax_invoices.description');

    const columns = useMemo<ColumnDef<TaxInvoice>[]>(
        () => [
            createTextColumn<TaxInvoice>({
                accessorKey: 'tax_invoice_number',
                label: {
                    key: 'column.tax_invoice_number',
                    fallback: 'Tax invoice number',
                },
                primary: true,
                mobile: 'title',
                description: (row) => row.counterparty_name,
            }),
            createTextColumn<TaxInvoice>({
                accessorKey: 'counterparty_name',
                label: { key: 'column.counterparty', fallback: 'Counterparty' },
                mobile: 'detail',
            }),
            createDateColumn<TaxInvoice>({
                accessorKey: 'tax_date',
                label: { key: 'column.tax_date', fallback: 'Tax date' },
                mobile: 'detail',
            }),
            {
                id: 'status',
                accessorFn: (row) => row.status,
                header: () => (
                    <LabelText
                        label={{ key: 'column.status', fallback: 'Status' }}
                    />
                ),
                meta: {
                    mobile: 'badge',
                    mobileLabel: { key: 'column.status', fallback: 'Status' },
                },
                cell: ({ row }) => (
                    <TaxInvoiceStatusBadge status={row.original.status} />
                ),
            },
            createActionsColumn<TaxInvoice>({
                onView: setDetailTarget,
                onEdit: canEdit ? crud.handleEdit : undefined,
                onDelete: canDelete ? crud.handleDelete : undefined,
                canEdit: (invoice) => invoice.status === 'draft',
                canDelete: (invoice) => invoice.status === 'draft',
            }),
        ],
        [canEdit, canDelete, crud.handleEdit, crud.handleDelete],
    );

    const filterFields: FieldDescriptor[] = [
        ...createSimpleEntityFilterFields({
            key: 'page.tax_invoices.search_placeholder',
            fallback: 'Search tax invoices...',
        }),
        ...taxPeriodFilterFields(),
    ];

    const summaryItems: TaxSummaryItem[] = [
        {
            key: 'total',
            title: translateOr(
                t,
                'tax_invoices.summary_total',
                'Total documents',
            ),
            icon: FileText,
            value: crud.meta.total,
        },
    ];

    const openAction = (mode: ActionMode) => (invoice: TaxInvoice) =>
        setActionTarget({ mode, invoice });

    return (
        <>
            <Helmet>
                <title>{pageTitle}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    { title: t('menu.dashboard'), href: '/dashboard' },
                    { title: pageTitle, href: '/tax-invoices' },
                ]}
            >
                <div className="flex w-full flex-col gap-3 overflow-x-auto p-4 max-md:gap-0.5 max-md:px-2 max-md:py-1">
                    <PageHeader title={pageTitle} description={description} />
                    <TaxSummaryCards
                        items={summaryItems}
                        formatValue={(value) => String(value)}
                    />
                    <DataTable<TaxInvoice>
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
                            crud.handleFilterChange(withoutEmptyTaxPeriod(next))
                        }
                        onResetFilters={crud.resetFilters}
                        filterFields={filterFields}
                        entityName={pageTitle}
                        exportEndpoint=""
                        onAdd={canCreate ? crud.handleAdd : undefined}
                        onView={setDetailTarget}
                    />
                </div>
            </AppLayout>

            <TaxInvoiceFormDialog
                open={crud.isFormOpen}
                onOpenChange={crud.handleFormClose}
                entity={crud.selectedItem}
                onSubmit={crud.handleFormSubmit}
                isLoading={crud.isCreating || crud.isUpdating}
            />

            <TaxInvoiceDetailDialog
                open={detailTarget !== null}
                onClose={() => setDetailTarget(null)}
                invoice={detailTarget}
                actions={{
                    canCreate,
                    canEdit,
                    canDelete,
                    onEdit: (invoice) => {
                        setDetailTarget(null);
                        crud.handleEdit(invoice);
                    },
                    onDelete: (invoice) => {
                        setDetailTarget(null);
                        crud.handleDelete(invoice);
                    },
                    onReady: (invoice) =>
                        actions.transition.mutate({
                            ulid: invoice.ulid,
                            action: 'ready',
                        }),
                    onReplace: openAction('replace'),
                    onNotaRetur: openAction('nota_retur'),
                    onCancel: (invoice) =>
                        actions.transition.mutate({
                            ulid: invoice.ulid,
                            action: 'cancel',
                        }),
                }}
            />

            <TaxInvoiceActionDialog
                open={actionTarget !== null}
                onOpenChange={(open) => !open && setActionTarget(null)}
                mode={actionTarget?.mode ?? 'replace'}
                invoice={actionTarget?.invoice ?? null}
                isLoading={
                    actions.replace.isPending || actions.notaRetur.isPending
                }
                onSubmit={(
                    data: ReplaceTaxInvoiceFormData | NotaReturFormData,
                ) => {
                    if (!actionTarget) return;

                    if (actionTarget.mode === 'replace') {
                        actions.replace.mutate({
                            ulid: actionTarget.invoice.ulid,
                            payload: data as ReplaceTaxInvoiceFormData,
                        });
                        return;
                    }

                    actions.notaRetur.mutate({
                        ulid: actionTarget.invoice.ulid,
                        payload: data as NotaReturFormData,
                    });
                }}
            />

            <DeleteConfirmationDialog
                open={!!crud.itemToDelete}
                onOpenChange={(open) => !open && crud.handleDeleteCancel()}
                item={crud.itemToDelete}
                onConfirm={crud.handleDeleteConfirm}
                isLoading={crud.isDeleting}
                getDeleteMessage={crud.getDeleteMessage}
            />
        </>
    );
}
