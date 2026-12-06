'use client';

import { PageHeader } from '@/components/common/PageHeader';
import { useTranslation } from '@/contexts/i18n-context';
import AppLayout from '@/layouts/app-layout';
import { Helmet } from 'react-helmet-async';

// Placeholder sementara (Langkah 1). Diisi penuh pada langkah berikutnya.
export default function CoretaxExportsPage() {
    const { t } = useTranslation();
    const pageTitle = t('page.coretax_exports.title');

    return (
        <>
            <Helmet>
                <title>{pageTitle}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    { title: t('menu.dashboard'), href: '/dashboard' },
                    { title: pageTitle, href: '/coretax-exports' },
                ]}
            >
                <div className="flex w-full flex-col gap-3 p-4">
                    <PageHeader title={pageTitle} />
                </div>
            </AppLayout>
        </>
    );
}
