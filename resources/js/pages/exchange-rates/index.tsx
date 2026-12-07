'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { CurrenciesTab } from '@/components/exchange-rates/CurrenciesTab';
import { ExchangeRatesTab } from '@/components/exchange-rates/ExchangeRatesTab';
import { ResolveRateDialog } from '@/components/exchange-rates/ResolveRateDialog';
import { FxPageShell } from '@/components/fx/FxPageShell';
import { Button } from '@/components/ui/button';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import type { BreadcrumbItem } from '@/types';
import { useState } from 'react';
import { useSearchParams } from 'react-router-dom';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Accounting', titleKey: 'menu.accounting', href: '#' },
    {
        title: 'Exchange Rates',
        titleKey: 'menu.exchange_rates',
        href: '/exchange-rates',
    },
];

const TAB_RATES = 'rates';
const TAB_CURRENCIES = 'currencies';

export default function ExchangeRatesPage() {
    const [searchParams, setSearchParams] = useSearchParams();
    const activeTab =
        searchParams.get('tab') === TAB_CURRENCIES ? TAB_CURRENCIES : TAB_RATES;
    const [resolveOpen, setResolveOpen] = useState(false);

    const handleTabChange = (value: string) => {
        const next = new URLSearchParams(searchParams);
        if (value === TAB_RATES) {
            next.delete('tab');
        } else {
            next.set('tab', value);
        }
        setSearchParams(next, { replace: true });
    };

    return (
        <FxPageShell
            breadcrumbs={breadcrumbs}
            pageTitle="Exchange Rates"
            title={
                <LabelText
                    label={{
                        key: 'page.exchange_rates.title',
                        fallback: 'Exchange Rates',
                    }}
                />
            }
            description={
                <LabelText
                    label={{
                        key: 'page.exchange_rates.description',
                        fallback:
                            'Commercial (PSAK 10) and tax (KMK) rates to IDR, and the currencies available for transactions.',
                    }}
                />
            }
            actions={
                <Button
                    type="button"
                    variant="outline"
                    onClick={() => setResolveOpen(true)}
                >
                    <LabelText
                        label={{
                            key: 'fx.resolve.open',
                            fallback: 'Check Effective Rate',
                        }}
                    />
                </Button>
            }
        >
            <Tabs value={activeTab} onValueChange={handleTabChange}>
                <TabsList>
                    <TabsTrigger value={TAB_RATES}>
                        <LabelText
                            label={{
                                key: 'page.exchange_rates.tab_rates',
                                fallback: 'Exchange Rates',
                            }}
                        />
                    </TabsTrigger>
                    <TabsTrigger value={TAB_CURRENCIES}>
                        <LabelText
                            label={{
                                key: 'page.exchange_rates.tab_currencies',
                                fallback: 'Currencies',
                            }}
                        />
                    </TabsTrigger>
                </TabsList>
                <TabsContent value={TAB_RATES}>
                    <ExchangeRatesTab />
                </TabsContent>
                <TabsContent value={TAB_CURRENCIES}>
                    <CurrenciesTab />
                </TabsContent>
            </Tabs>
            <ResolveRateDialog
                open={resolveOpen}
                onOpenChange={setResolveOpen}
            />
        </FxPageShell>
    );
}
