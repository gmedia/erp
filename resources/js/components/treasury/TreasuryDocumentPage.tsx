'use client';

import { type ReactNode } from 'react';
import { Helmet } from 'react-helmet-async';

import { PageHeader } from '@/components/common/PageHeader';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';

interface TreasuryDocumentPageProps {
    i18nPrefix: string;
    path: string;
    /** Izin dasar modul (`cash_advance`, `expense_claim`) untuk tab semua dokumen. */
    permission: string;
    renderTab: (viaEss: boolean) => ReactNode;
}

/**
 * Halaman dokumen Treasury: tab "Semua" (izin modul) dan tab "Milik Saya (ESS)" (izin `ess`).
 * Bila hanya satu jalur yang boleh diakses, tab tunggal tampil tanpa bilah tab.
 */
export function TreasuryDocumentPage({
    i18nPrefix,
    path,
    permission,
    renderTab,
}: Readonly<TreasuryDocumentPageProps>) {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const showAll = can(permission);
    const showEss = can('ess');
    const title = t(`${i18nPrefix}.title`);

    let body: ReactNode = null;
    if (showAll && showEss) {
        body = (
            <Tabs defaultValue="all">
                <TabsList>
                    <TabsTrigger value="all">
                        {t(`${i18nPrefix}.tab_all`)}
                    </TabsTrigger>
                    <TabsTrigger value="ess">
                        {t(`${i18nPrefix}.tab_ess`)}
                    </TabsTrigger>
                </TabsList>
                <TabsContent value="all">{renderTab(false)}</TabsContent>
                <TabsContent value="ess">{renderTab(true)}</TabsContent>
            </Tabs>
        );
    } else if (showAll || showEss) {
        body = renderTab(!showAll);
    }

    return (
        <>
            <Helmet>
                <title>{title}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    { title: t('menu.dashboard'), href: '/dashboard' },
                    { title, href: path },
                ]}
            >
                <div className="flex w-full flex-col gap-3 overflow-x-auto p-4 max-md:gap-0.5 max-md:px-2 max-md:py-1">
                    <PageHeader
                        title={title}
                        description={t(`${i18nPrefix}.description`)}
                    />
                    {body}
                </div>
            </AppLayout>
        </>
    );
}
