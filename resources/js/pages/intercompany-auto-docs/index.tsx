'use client';

import { PageHeader } from '@/components/common/PageHeader';
import { LinksTab } from '@/components/intercompany-auto-docs/LinksTab';
import { RulesTab } from '@/components/intercompany-auto-docs/RulesTab';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/i18n-context';
import AppLayout from '@/layouts/app-layout';
import { Helmet } from 'react-helmet-async';

export default function IntercompanyAutoDocsPage() {
    const { t } = useTranslation();

    return (
        <>
            <Helmet>
                <title>{t('intercompany_auto_docs.title')}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    {
                        title: t('intercompany_auto_docs.title'),
                        href: '/intercompany-auto-docs',
                    },
                ]}
            >
                <div className="flex w-full flex-col gap-3 p-4 max-md:gap-2 max-md:px-2 max-md:py-1">
                    <PageHeader
                        title={t('intercompany_auto_docs.title')}
                        description={t('intercompany_auto_docs.description')}
                    />
                    <Tabs defaultValue="rules" className="w-full">
                        <TabsList scrollHint>
                            <TabsTrigger value="rules">
                                {t('intercompany_auto_docs.tab.rules')}
                            </TabsTrigger>
                            <TabsTrigger value="links">
                                {t('intercompany_auto_docs.tab.links')}
                            </TabsTrigger>
                        </TabsList>
                        <TabsContent value="rules">
                            <RulesTab />
                        </TabsContent>
                        <TabsContent value="links">
                            <LinksTab />
                        </TabsContent>
                    </Tabs>
                </div>
            </AppLayout>
        </>
    );
}
