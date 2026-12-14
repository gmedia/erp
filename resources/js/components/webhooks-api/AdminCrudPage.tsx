'use client';

import { PageHeader } from '@/components/common/PageHeader';
import type { TranslatableLabel } from '@/components/common/TranslatedText';
import { AdminCrudTable } from '@/components/webhooks-api/AdminCrudTable';
import { useTranslation } from '@/contexts/i18n-context';
import type { FilterState } from '@/hooks/useCrudFilters';
import type { CrudPageState } from '@/hooks/useCrudPage';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import type { ColumnDef } from '@tanstack/react-table';
import type { ReactNode } from 'react';
import { Helmet } from 'react-helmet-async';

interface AdminCrudPageProps<T extends object, F = unknown> {
    crud: CrudPageState<T, F, FilterState>;
    columns: ColumnDef<T>[];
    pageTitle: string;
    description: string;
    /** Path SPA halaman ini, dipakai breadcrumb terakhir. */
    href: string;
    searchPlaceholder: TranslatableLabel;
    /** Kode permission `create` / `edit` / `delete` untuk gating tombol & menu baris. */
    permissions: { create: string; edit: string; delete: string };
    getExtraActionItems: (item: T) => ReactNode[];
    headerActions?: ReactNode;
}

/**
 * Shell halaman admin API key / webhook: Helmet + layout + header + tabel CRUD
 * dengan gating permission yang identik di desktop dan kartu mobile.
 */
export function AdminCrudPage<T extends object, F = unknown>({
    crud,
    columns,
    pageTitle,
    description,
    href,
    searchPlaceholder,
    permissions,
    getExtraActionItems,
    headerActions,
}: Readonly<AdminCrudPageProps<T, F>>) {
    const { t } = useTranslation();
    const { can } = usePermissions();

    return (
        <>
            <Helmet>
                <title>{pageTitle}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    { title: t('menu.dashboard'), href: '/dashboard' },
                    { title: t('menu.admin'), href: '#' },
                    { title: pageTitle, href },
                ]}
            >
                <div className="flex w-full flex-col gap-3 overflow-x-auto p-4 max-md:gap-0.5 max-md:px-2 max-md:py-1">
                    <PageHeader
                        title={pageTitle}
                        description={description}
                        actions={headerActions}
                    />
                    <AdminCrudTable<T, F>
                        crud={crud}
                        columns={columns}
                        entityName={pageTitle}
                        searchPlaceholder={searchPlaceholder}
                        onAdd={
                            can(permissions.create) ? crud.handleAdd : undefined
                        }
                        onEdit={crud.handleEdit}
                        onDelete={crud.handleDelete}
                        canEdit={() => can(permissions.edit)}
                        canDelete={() => can(permissions.delete)}
                        getExtraActionItems={getExtraActionItems}
                    />
                </div>
            </AppLayout>
        </>
    );
}
