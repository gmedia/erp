'use client';

import { DataTable } from '@/components/common/DataTableCore';
import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import {
    createSelectFilterField,
    createTextFilterField,
    type FieldDescriptor,
} from '@/components/common/filters';
import { PageHeader } from '@/components/common/PageHeader';
import {
    COMPANIES_API,
    COMPANIES_QUERY_KEY,
    COMPANY_SUMMARY_QUERY_KEY,
    toCompanyPayload,
} from '@/components/companies/company-helpers';
import { createCompanyColumns } from '@/components/companies/CompanyColumns';
import { CompanyForm } from '@/components/companies/CompanyForm';
import { CompanySummaryCards } from '@/components/companies/CompanySummaryCards';
import { CompanyViewDialog } from '@/components/companies/CompanyViewDialog';
import { useTranslation } from '@/contexts/i18n-context';
import { useCrudPage } from '@/hooks/useCrudPage';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import { getActiveCompanyId, setActiveCompanyId } from '@/lib/active-company';
import { type BreadcrumbItem } from '@/types';
import { type Company } from '@/types/company';
import { type CompanyFormData } from '@/utils/company-schemas';
import { type ApiError } from '@/utils/errorHandling';
import { useQueryClient } from '@tanstack/react-query';
import { useCallback, useMemo, useRef, useState } from 'react';
import { Helmet } from 'react-helmet-async';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Master Data', titleKey: 'menu.master.data', href: '#' },
    { title: 'Companies', titleKey: 'menu.company', href: '/companies' },
];

const PAGE = 'page.companies';

export default function CompaniesPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    // Tambah dan hapus hanya untuk admin lintas perusahaan, sama dengan aturan server.
    const canManageAll = can('view_all_companies');
    const queryClient = useQueryClient();
    const [serverError, setServerError] = useState<string | null>(null);
    // Perusahaan aktif yang sedang dinonaktifkan/dihapus: pilihannya baru dilepas setelah mutasi sukses
    // (bila gagal 422 pilihan tetap sinkron dengan EntitySwitcher).
    const releaseActiveOnSuccess = useRef(false);

    const handleError = useCallback((error: ApiError) => {
        releaseActiveOnSuccess.current = false;
        // 422 hierarki (siklus/induk diri sendiri) tampil sebagai banner inline di dialog.
        setServerError(
            error.details?.parent_company_id?.[0] ??
                (error.statusCode === 422 ? error.message : null),
        );
    }, []);

    const crud = useCrudPage<Company, CompanyFormData>({
        entityName: 'Company',
        toastEntityName: t(`${PAGE}.entity_name`),
        apiEndpoint: COMPANIES_API,
        queryKey: COMPANIES_QUERY_KEY,
        identifierKey: 'ulid',
        initialFilters: { search: '', consolidation_method: '', is_active: '' },
        loadDetailOnEdit: false,
        onError: handleError,
        // Daftar perusahaan yang dapat dipilih di switcher header ikut disegarkan.
        onMutationSuccess: () => {
            if (releaseActiveOnSuccess.current) {
                releaseActiveOnSuccess.current = false;
                setActiveCompanyId(null);
                void queryClient.invalidateQueries();

                return;
            }
            void queryClient.invalidateQueries({
                queryKey: COMPANY_SUMMARY_QUERY_KEY,
            });
        },
    });

    const {
        handleFormSubmit,
        handleAdd,
        handleEdit,
        handleFormClose,
        handleDeleteConfirm,
        itemToDelete,
    } = crud;

    // Menghapus entitas yang sedang aktif: pilihannya dilepas setelah DELETE sukses. Endpoint master
    // perusahaan tidak membawa `X-Company-Id` (lihat lib/axios.ts), jadi tidak ada 403 di sela itu.
    const onConfirmDelete = useCallback(() => {
        releaseActiveOnSuccess.current =
            itemToDelete !== null &&
            getActiveCompanyId() === String(itemToDelete.id);
        handleDeleteConfirm();
    }, [itemToDelete, handleDeleteConfirm]);

    const columns = useMemo(
        () =>
            createCompanyColumns({
                onView: crud.handleView,
                onEdit: can('company.edit')
                    ? (item) => {
                          setServerError(null);
                          handleEdit(item);
                      }
                    : undefined,
                onDelete:
                    canManageAll && can('company.delete')
                        ? crud.handleDelete
                        : undefined,
            }),
        [can, canManageAll, crud.handleView, crud.handleDelete, handleEdit],
    );

    const filterFields = useMemo((): FieldDescriptor[] => {
        const label = (key: string, fallback: string) => ({
            key: `${PAGE}.${key}`,
            fallback,
        });

        return [
            createTextFilterField(
                'search',
                { key: 'column.search', fallback: 'Search' },
                label(
                    'search_placeholder',
                    'Search code, name, or legal name...',
                ),
            ),
            createSelectFilterField(
                'consolidation_method',
                label('col_consolidation', 'Consolidation'),
                (['full', 'equity', 'none'] as const).map((method) => ({
                    value: method,
                    label: label(`consolidation_${method}`, method),
                })),
                label('all_methods', 'All methods'),
            ),
            createSelectFilterField(
                'is_active',
                label('col_status', 'Status'),
                [
                    { value: '1', label: label('status_active', 'Active') },
                    { value: '0', label: label('status_inactive', 'Inactive') },
                ],
                label('all_statuses', 'All statuses'),
            ),
        ];
    }, []);

    const onSubmit = useCallback(
        (data: CompanyFormData) => {
            setServerError(null);
            releaseActiveOnSuccess.current =
                crud.selectedItem !== null &&
                !data.is_active &&
                getActiveCompanyId() === String(crud.selectedItem.id);
            handleFormSubmit(toCompanyPayload(data) as never);
        },
        [handleFormSubmit, crud.selectedItem],
    );

    const onFormOpenChange = useCallback(
        (open: boolean) => {
            if (!open) setServerError(null);
            handleFormClose(open);
        },
        [handleFormClose],
    );

    return (
        <>
            <Helmet>
                <title>{t(`${PAGE}.title`)}</title>
            </Helmet>
            <AppLayout breadcrumbs={breadcrumbs}>
                <div className="flex w-full flex-col gap-3 p-4 max-md:gap-0.5 max-md:px-2 max-md:py-1">
                    <PageHeader
                        title={t(`${PAGE}.title`)}
                        description={t(`${PAGE}.description`)}
                    />
                    <CompanySummaryCards />
                    <DataTable<Company>
                        columns={columns}
                        data={crud.data}
                        pagination={crud.tablePagination}
                        onPageChange={crud.handlePageChange}
                        onPageSizeChange={crud.handlePageSizeChange}
                        onSearchChange={crud.handleSearchChange}
                        isLoading={crud.isLoading}
                        onView={crud.handleView}
                        filterValue={crud.filterValue}
                        filters={
                            crud.filters as Record<
                                string,
                                string | number | undefined
                            >
                        }
                        onFilterChange={(next) =>
                            crud.handleFilterChange(
                                next as Partial<typeof crud.filters>,
                            )
                        }
                        onResetFilters={crud.resetFilters}
                        filterFields={filterFields}
                        exportEndpoint=""
                        entityName="Company"
                        searchPlaceholder={t(`${PAGE}.search_placeholder`)}
                        onAdd={
                            canManageAll && can('company.create')
                                ? () => {
                                      setServerError(null);
                                      handleAdd();
                                  }
                                : undefined
                        }
                    />
                </div>
                <CompanyForm
                    open={crud.isFormOpen}
                    onOpenChange={onFormOpenChange}
                    entity={crud.selectedItem}
                    onSubmit={onSubmit}
                    isLoading={crud.isCreating || crud.isUpdating}
                    serverError={serverError}
                />
                <CompanyViewDialog
                    open={crud.isViewModalOpen}
                    onClose={crud.handleViewClose}
                    item={crud.viewItem}
                />
                <DeleteConfirmationDialog
                    open={crud.itemToDelete !== null}
                    onOpenChange={(next) => {
                        if (!next) crud.handleDeleteCancel();
                    }}
                    item={crud.itemToDelete}
                    onConfirm={onConfirmDelete}
                    isLoading={crud.isDeleting}
                    getDeleteMessage={(item) =>
                        t(`${PAGE}.delete_message`, { name: item.name })
                    }
                />
            </AppLayout>
        </>
    );
}
