'use client';

import { PageHeader } from '@/components/common/PageHeader';
import type { TranslatableLabel } from '@/components/common/TranslatedText';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { AdminCrudTable } from '@/components/webhooks-api/AdminCrudTable';
import { useTranslation } from '@/contexts/i18n-context';
import type { FilterState } from '@/hooks/useCrudFilters';
import type { CrudPageState } from '@/hooks/useCrudPage';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import type { ColumnDef } from '@tanstack/react-table';
import type { ReactNode } from 'react';
import { Helmet } from 'react-helmet-async';

const LIST_TAB = 'list';

/** Tab tambahan di samping tab daftar; `content` baru ter-mount saat tab dibuka. */
export interface AdminCrudExtraTab {
    value: string;
    label: ReactNode;
    content: ReactNode;
    testId?: string;
}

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
    /** Tab tambahan setelah tab daftar. Kosong = halaman tanpa tab (perilaku bawaan). */
    extraTabs?: AdminCrudExtraTab[];
    /** Label tab daftar saat `extraTabs` dipakai; bawaan: judul halaman. */
    listTabLabel?: ReactNode;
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
    extraTabs,
    listTabLabel,
}: Readonly<AdminCrudPageProps<T, F>>) {
    const { t } = useTranslation();
    const { can } = usePermissions();

    const table = (
        <AdminCrudTable<T, F>
            crud={crud}
            columns={columns}
            entityName={pageTitle}
            searchPlaceholder={searchPlaceholder}
            onAdd={can(permissions.create) ? crud.handleAdd : undefined}
            onEdit={crud.handleEdit}
            onDelete={crud.handleDelete}
            canEdit={() => can(permissions.edit)}
            canDelete={() => can(permissions.delete)}
            getExtraActionItems={getExtraActionItems}
        />
    );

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
                    {extraTabs && extraTabs.length > 0 ? (
                        <Tabs defaultValue={LIST_TAB}>
                            <TabsList>
                                <TabsTrigger value={LIST_TAB}>
                                    {listTabLabel ?? pageTitle}
                                </TabsTrigger>
                                {extraTabs.map((tab) => (
                                    <TabsTrigger
                                        key={tab.value}
                                        value={tab.value}
                                        data-testid={tab.testId}
                                    >
                                        {tab.label}
                                    </TabsTrigger>
                                ))}
                            </TabsList>
                            <TabsContent value={LIST_TAB} className="mt-1">
                                {table}
                            </TabsContent>
                            {extraTabs.map((tab) => (
                                <TabsContent
                                    key={tab.value}
                                    value={tab.value}
                                    className="mt-1"
                                >
                                    {tab.content}
                                </TabsContent>
                            ))}
                        </Tabs>
                    ) : (
                        table
                    )}
                </div>
            </AppLayout>
        </>
    );
}
