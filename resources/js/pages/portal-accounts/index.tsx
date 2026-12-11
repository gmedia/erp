'use client';

import { DataTable } from '@/components/common/DataTableCore';
import { DeleteConfirmationDialog } from '@/components/common/DeleteConfirmationDialog';
import {
    createSelectFilterField,
    createTextFilterField,
    type FieldDescriptor,
} from '@/components/common/filters';
import { PageBanner } from '@/components/common/PageBanner';
import { PageHeader } from '@/components/common/PageHeader';
import {
    portalAccountColumns,
    portalAccountExtraActions,
} from '@/components/portal-accounts/PortalAccountColumns';
import {
    PortalAccountForm,
    type PortalAccountFormValues,
} from '@/components/portal-accounts/PortalAccountForm';
import { ResetPortalPasswordDialog } from '@/components/portal-accounts/ResetPortalPasswordDialog';
import { useTranslation } from '@/contexts/i18n-context';
import { type FilterState } from '@/hooks/useCrudFilters';
import { useCrudPage } from '@/hooks/useCrudPage';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import axios from '@/lib/axios';
import type {
    PortalAccount,
    PortalAccountPayload,
    PortalAccountsMeta,
} from '@/types/portal';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useCallback, useMemo, useState } from 'react';
import { Helmet } from 'react-helmet-async';
import { Link } from 'react-router-dom';
import { toast } from 'sonner';

const ENDPOINT = '/api/portal-accounts';
const QUERY_KEY = ['portal-accounts'];

interface PortalAccountFilters extends FilterState {
    portal_type?: string;
    is_active?: string;
}

function toPayload(
    values: PortalAccountFormValues,
    isEdit: boolean,
): PortalAccountPayload {
    const payload: PortalAccountPayload = {
        name: values.name,
        email: values.email,
        is_active: values.is_active,
        ...(values.password !== '' ? { password: values.password } : {}),
    };

    if (isEdit) {
        return payload;
    }

    return {
        ...payload,
        portal_type: values.portal_type,
        customer_id:
            values.portal_type === 'customer' && values.customer_id !== ''
                ? Number(values.customer_id)
                : null,
        supplier_id:
            values.portal_type === 'supplier' && values.supplier_id !== ''
                ? Number(values.supplier_id)
                : null,
    };
}

export default function PortalAccountsPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();
    const [resetAccount, setResetAccount] = useState<PortalAccount | null>(
        null,
    );
    const pageTitle = t('portal_ui.accounts.title');

    const crud = useCrudPage<
        PortalAccount,
        PortalAccountPayload,
        PortalAccountFilters
    >({
        entityName: pageTitle,
        apiEndpoint: ENDPOINT,
        queryKey: QUERY_KEY,
        identifierKey: 'ulid',
        initialFilters: { search: '', portal_type: '', is_active: '' },
        getDeleteMessage: (item) =>
            t('portal_ui.accounts.delete_message', { name: item.name }),
    });

    const companyQuery = useQuery({
        queryKey: [...QUERY_KEY, 'company'],
        staleTime: 60_000,
        retry: false,
        queryFn: async () => {
            const response = await axios.get(ENDPOINT, {
                params: { per_page: 1 },
            });

            return (response.data?.meta?.company ??
                null) as PortalAccountsMeta['company'];
        },
    });

    const invalidate = (): void => {
        void queryClient.invalidateQueries({ queryKey: QUERY_KEY });
        void queryClient.invalidateQueries({
            queryKey: [...QUERY_KEY, 'company'],
        });
    };

    const toggle = useMutation({
        mutationFn: async (item: PortalAccount) =>
            axios.put(`${ENDPOINT}/${item.ulid}`, {
                is_active: !item.is_active,
            }),
        onSuccess: () => {
            invalidate();
            toast.success(t('portal_ui.accounts.toggle_success'));
        },
        onError: () => toast.error(t('portal_ui.accounts.toggle_failed')),
    });

    const resetPassword = useMutation({
        mutationFn: async ({
            account,
            password,
        }: {
            account: PortalAccount;
            password: string;
        }) => axios.put(`${ENDPOINT}/${account.ulid}`, { password }),
        onSuccess: () => {
            invalidate();
            toast.success(t('portal_ui.accounts.reset_success'));
            setResetAccount(null);
        },
        onError: () => toast.error(t('portal_ui.accounts.reset_failed')),
    });

    const columns = useMemo(() => portalAccountColumns(), []);

    const filterFields = useMemo((): FieldDescriptor[] => {
        const label = (key: string, fallback: string) => ({
            key: `portal_ui.accounts.${key}`,
            fallback,
        });

        return [
            createTextFilterField(
                'search',
                { key: 'column.search', fallback: 'Search' },
                label('search_placeholder', 'Search name or email...'),
            ),
            createSelectFilterField(
                'portal_type',
                label('filter_type', 'Portal type'),
                [
                    {
                        value: 'customer',
                        label: label('type_customer', 'Customer'),
                    },
                    {
                        value: 'supplier',
                        label: label('type_supplier', 'Supplier'),
                    },
                ],
                label('all_types', 'All types'),
            ),
            createSelectFilterField(
                'is_active',
                label('filter_status', 'Status'),
                [
                    { value: '1', label: label('status_active', 'Active') },
                    {
                        value: '0',
                        label: label('status_inactive', 'Inactive'),
                    },
                ],
                label('all_statuses', 'All statuses'),
            ),
        ];
    }, []);

    const handleSubmit = useCallback(
        (values: PortalAccountFormValues): void => {
            crud.handleFormSubmit(
                toPayload(values, crud.selectedItem !== null) as never,
            );
        },
        [crud],
    );

    const company = companyQuery.data ?? null;

    return (
        <>
            <Helmet>
                <title>{pageTitle}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    { title: t('menu.dashboard'), href: '/dashboard' },
                    { title: t('menu.admin'), href: '#' },
                    { title: pageTitle, href: '/portal-accounts' },
                ]}
            >
                <div className="flex w-full flex-col gap-3 overflow-x-auto p-4 max-md:gap-0.5 max-md:px-2 max-md:py-1">
                    <PageHeader
                        title={pageTitle}
                        description={t('portal_ui.accounts.description')}
                    />

                    {company !== null && !company.portal_enabled ? (
                        <PageBanner
                            tone="warning"
                            title={t(
                                'portal_ui.accounts.banner_disabled_title',
                            )}
                            action={
                                can('company') ? (
                                    <Link
                                        to="/companies"
                                        className="underline-offset-4 hover:underline"
                                    >
                                        {t('portal_ui.accounts.manage_company')}
                                    </Link>
                                ) : undefined
                            }
                        >
                            {t('portal_ui.accounts.banner_disabled_body')}
                        </PageBanner>
                    ) : null}

                    {company !== null && company.portal_enabled ? (
                        <PageBanner
                            tone="success"
                            title={t('portal_ui.accounts.banner_enabled_title')}
                        >
                            {t('portal_ui.accounts.banner_enabled_body')}
                        </PageBanner>
                    ) : null}

                    <DataTable<PortalAccount>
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
                                next as Partial<PortalAccountFilters>,
                            )
                        }
                        onResetFilters={crud.resetFilters}
                        filterFields={filterFields}
                        exportEndpoint=""
                        entityName={pageTitle}
                        onAdd={
                            can('portal_accounts.create')
                                ? crud.handleAdd
                                : undefined
                        }
                        onEdit={
                            can('portal_accounts.edit')
                                ? crud.handleEdit
                                : undefined
                        }
                        onDelete={
                            can('portal_accounts.delete')
                                ? crud.handleDelete
                                : undefined
                        }
                        canEdit={() => can('portal_accounts.edit')}
                        canDelete={() => can('portal_accounts.delete')}
                        getExtraActionItems={(item) =>
                            portalAccountExtraActions(
                                item,
                                {
                                    canEdit: can('portal_accounts.edit'),
                                    onToggleActive: (account) =>
                                        toggle.mutate(account),
                                    onResetPassword: (account) =>
                                        setResetAccount(account),
                                },
                                t,
                            )
                        }
                    />
                </div>
            </AppLayout>

            <PortalAccountForm
                open={crud.isFormOpen}
                onOpenChange={crud.handleFormClose}
                entity={crud.selectedItem}
                isLoading={crud.isCreating || crud.isUpdating}
                onSubmit={handleSubmit}
            />

            <ResetPortalPasswordDialog
                open={resetAccount !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setResetAccount(null);
                    }
                }}
                account={resetAccount}
                isLoading={resetPassword.isPending}
                onSubmit={(password) => {
                    if (resetAccount !== null) {
                        resetPassword.mutate({
                            account: resetAccount,
                            password,
                        });
                    }
                }}
            />

            <DeleteConfirmationDialog<PortalAccount>
                open={crud.itemToDelete !== null}
                onOpenChange={(open) => !open && crud.handleDeleteCancel()}
                item={crud.itemToDelete}
                onConfirm={crud.handleDeleteConfirm}
                isLoading={crud.isDeleting}
                getDeleteMessage={crud.getDeleteMessage}
                title={t('portal_ui.accounts.delete_title')}
            />
        </>
    );
}
