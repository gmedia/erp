'use client';

import { PageHeader } from '@/components/common/PageHeader';
import { PettyCashFundsTab } from '@/components/petty-cash/PettyCashFundsTab';
import { PettyCashTransactionsTab } from '@/components/petty-cash/PettyCashTransactionsTab';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/i18n-context';
import AppLayout from '@/layouts/app-layout';
import { Helmet } from 'react-helmet-async';

export default function PettyCashPage() {
    const { t } = useTranslation();
    const pageTitle = t('page.petty_cash.title');

    return (
        <>
            <Helmet>
                <title>{pageTitle}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    { title: t('menu.dashboard'), href: '/dashboard' },
                    { title: pageTitle, href: '/petty-cash' },
                ]}
            >
                <div className="flex w-full flex-col gap-3 overflow-x-auto p-4 max-md:gap-0.5 max-md:px-2 max-md:py-1">
                    <PageHeader
                        title={pageTitle}
                        description={t('page.petty_cash.description')}
                    />
                    <Tabs defaultValue="transactions">
                        <TabsList>
                            <TabsTrigger value="transactions">
                                {t('page.petty_cash.tab_transactions')}
                            </TabsTrigger>
                            <TabsTrigger value="funds">
                                {t('page.petty_cash.tab_funds')}
                            </TabsTrigger>
                        </TabsList>
                        <TabsContent value="transactions">
                            <PettyCashTransactionsTab />
                        </TabsContent>
                        <TabsContent value="funds">
                            <PettyCashFundsTab />
                        </TabsContent>
                    </Tabs>
                </div>
            </AppLayout>
        </>
    );
}
