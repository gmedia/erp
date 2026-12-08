'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { FxPageShell } from '@/components/fx/FxPageShell';
import { IntercompanyReconciliationTab } from '@/components/intercompany/IntercompanyReconciliationTab';
import { IntercompanyRulesTab } from '@/components/intercompany/IntercompanyRulesTab';
import { IntercompanySummaryCards } from '@/components/intercompany/IntercompanySummaryCards';
import { IntercompanyTransactionsTab } from '@/components/intercompany/IntercompanyTransactionsTab';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import type { BreadcrumbItem } from '@/types';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Accounting', titleKey: 'menu.accounting', href: '#' },
    {
        title: 'Intercompany',
        titleKey: 'menu.intercompany_transactions',
        href: '/accounting/intercompany',
    },
];

export default function IntercompanyPage() {
    return (
        <FxPageShell
            breadcrumbs={breadcrumbs}
            pageTitle="Intercompany"
            title={
                <LabelText
                    label={{
                        key: 'page.intercompany.title',
                        fallback: 'Intercompany',
                    }}
                />
            }
            description={
                <LabelText
                    label={{
                        key: 'page.intercompany.description',
                        fallback:
                            'Transactions between group companies with paired mirror journals, reconciliation, and elimination rules.',
                    }}
                />
            }
        >
            <IntercompanySummaryCards />
            <Tabs defaultValue="transactions" className="w-full">
                <TabsList scrollHint>
                    <TabsTrigger value="transactions">
                        <LabelText
                            label={{
                                key: 'page.intercompany.tab.transactions',
                                fallback: 'Transactions',
                            }}
                        />
                    </TabsTrigger>
                    <TabsTrigger value="reconciliation">
                        <LabelText
                            label={{
                                key: 'page.intercompany.tab.reconciliation',
                                fallback: 'Reconciliation',
                            }}
                        />
                    </TabsTrigger>
                    <TabsTrigger value="rules">
                        <LabelText
                            label={{
                                key: 'page.intercompany.tab.rules',
                                fallback: 'Elimination Rules',
                            }}
                        />
                    </TabsTrigger>
                </TabsList>
                <TabsContent value="transactions">
                    <IntercompanyTransactionsTab />
                </TabsContent>
                <TabsContent value="reconciliation">
                    <IntercompanyReconciliationTab />
                </TabsContent>
                <TabsContent value="rules">
                    <IntercompanyRulesTab />
                </TabsContent>
            </Tabs>
        </FxPageShell>
    );
}
