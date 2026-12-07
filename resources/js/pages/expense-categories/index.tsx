'use client';

import { DataTable } from '@/components/common/DataTableCore';
import {
    createSimpleEntityFilterFields,
    type FieldDescriptor,
} from '@/components/common/filters';
import { PageHeader } from '@/components/common/PageHeader';
import { expenseCategoryColumns } from '@/components/expense-categories/ExpenseCategoryColumns';
import { ExpenseCategoryForm } from '@/components/expense-categories/ExpenseCategoryForm';
import { TreasuryCrudDeleteDialog } from '@/components/treasury/TreasuryCrudDeleteDialog';
import { useTranslation } from '@/contexts/i18n-context';
import { useCrudPage } from '@/hooks/useCrudPage';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import {
    type ExpenseCategory,
    type ExpenseCategoryFormData,
} from '@/types/treasury';
import { translateOr } from '@/utils/i18nFallback';
import { useMemo } from 'react';
import { Helmet } from 'react-helmet-async';

const ENDPOINT = '/api/expense-categories';
const QUERY_KEY = ['expense-categories'];

export default function ExpenseCategoriesPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const canCreate = can('expense_category.create');
    const canEdit = can('expense_category.edit');
    const canDelete = can('expense_category.delete');

    const pageTitle = t('page.expense_categories.title');
    const description = t('page.expense_categories.description');

    const crud = useCrudPage<ExpenseCategory, ExpenseCategoryFormData>({
        entityName: 'Expense Category',
        toastEntityName: pageTitle,
        apiEndpoint: ENDPOINT,
        queryKey: QUERY_KEY,
        identifierKey: 'ulid',
        initialFilters: { search: '' },
        getDeleteMessage: (category) =>
            translateOr(
                t,
                'page.expense_categories.delete_message',
                `This action cannot be undone. This will permanently delete ${category.name}.`,
                { name: category.name },
            ),
    });

    const columns = useMemo(
        () =>
            expenseCategoryColumns({
                canEdit,
                canDelete,
                onEdit: crud.handleEdit,
                onDelete: crud.handleDelete,
            }),
        [canEdit, canDelete, crud.handleEdit, crud.handleDelete],
    );

    const filterFields: FieldDescriptor[] = createSimpleEntityFilterFields({
        key: 'page.expense_categories.search_placeholder',
        fallback: 'Search code or name...',
    });

    return (
        <>
            <Helmet>
                <title>{pageTitle}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    { title: t('menu.dashboard'), href: '/dashboard' },
                    { title: pageTitle, href: '/expense-categories' },
                ]}
            >
                <div className="flex w-full flex-col gap-3 overflow-x-auto p-4 max-md:gap-0.5 max-md:px-2 max-md:py-1">
                    <PageHeader title={pageTitle} description={description} />
                    <DataTable<ExpenseCategory>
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
                        entityName={pageTitle}
                        exportEndpoint=""
                        onAdd={canCreate ? crud.handleAdd : undefined}
                    />
                </div>
            </AppLayout>

            <ExpenseCategoryForm
                open={crud.isFormOpen}
                onOpenChange={crud.handleFormClose}
                entity={crud.selectedItem}
                onSubmit={crud.handleFormSubmit}
                isLoading={crud.isCreating || crud.isUpdating}
            />

            <TreasuryCrudDeleteDialog
                itemToDelete={crud.itemToDelete}
                handleDeleteConfirm={crud.handleDeleteConfirm}
                handleDeleteCancel={crud.handleDeleteCancel}
                isDeleting={crud.isDeleting}
                getDeleteMessage={crud.getDeleteMessage}
            />
        </>
    );
}
