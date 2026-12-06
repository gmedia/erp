'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { ExpiringLotsTab } from '@/components/lot-serial/ExpiringLotsTab';
import { LotSerialPageShell } from '@/components/lot-serial/LotSerialPageShell';
import { ProductLotsTab } from '@/components/lot-serial/ProductLotsTab';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import type { BreadcrumbItem } from '@/types';
import { useState } from 'react';
import { useSearchParams } from 'react-router-dom';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Inventory', titleKey: 'menu.inventory', href: '#' },
    {
        title: 'Lots & Expiry',
        titleKey: 'menu.product_lots',
        href: '/product-lots',
    },
];

const TAB_ALL = 'all';
const TAB_EXPIRING = 'expiring';

export default function ProductLotsPage() {
    const [searchParams, setSearchParams] = useSearchParams();
    const activeTab =
        searchParams.get('tab') === TAB_EXPIRING ? TAB_EXPIRING : TAB_ALL;
    const [barcodeOpen, setBarcodeOpen] = useState(false);

    const handleTabChange = (value: string) => {
        const next = new URLSearchParams(searchParams);
        if (value === TAB_ALL) {
            next.delete('tab');
        } else {
            next.set('tab', value);
        }
        setSearchParams(next, { replace: true });
    };

    return (
        <LotSerialPageShell
            breadcrumbs={breadcrumbs}
            pageTitle="Lots & Expiry"
            title={
                <LabelText
                    label={{
                        key: 'page.product_lots.title',
                        fallback: 'Lots & Expiry',
                    }}
                />
            }
            description={
                <LabelText
                    label={{
                        key: 'page.product_lots.description',
                        fallback:
                            'Batches of tracked products with expiry dates, quantities, and stock movement history.',
                    }}
                />
            }
            barcodeOpen={barcodeOpen}
            onBarcodeOpenChange={setBarcodeOpen}
        >
            <Tabs value={activeTab} onValueChange={handleTabChange}>
                <TabsList>
                    <TabsTrigger value={TAB_ALL}>
                        <LabelText
                            label={{
                                key: 'page.product_lots.tab_all',
                                fallback: 'All Lots',
                            }}
                        />
                    </TabsTrigger>
                    <TabsTrigger value={TAB_EXPIRING}>
                        <LabelText
                            label={{
                                key: 'page.product_lots.tab_expiring',
                                fallback: 'Expiring Soon',
                            }}
                        />
                    </TabsTrigger>
                </TabsList>
                <TabsContent value={TAB_ALL}>
                    <ProductLotsTab />
                </TabsContent>
                <TabsContent value={TAB_EXPIRING}>
                    <ExpiringLotsTab />
                </TabsContent>
            </Tabs>
        </LotSerialPageShell>
    );
}
