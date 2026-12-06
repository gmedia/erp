'use client';

import { PageHeader } from '@/components/common/PageHeader';
import { LabelText } from '@/components/common/TranslatedText';
import { ExpiringLotsTab } from '@/components/lot-serial/ExpiringLotsTab';
import { ProductLotsTab } from '@/components/lot-serial/ProductLotsTab';
import { Button } from '@/components/ui/button';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import AppLayout from '@/layouts/app-layout';
import type { BreadcrumbItem } from '@/types';
import { ScanBarcode } from 'lucide-react';
import { useState } from 'react';
import { Helmet } from 'react-helmet-async';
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
        <>
            <Helmet>
                <title>Lots & Expiry</title>
            </Helmet>
            <AppLayout breadcrumbs={breadcrumbs}>
                <div className="flex w-full flex-col gap-3 p-4 max-md:gap-0.5 max-md:px-2 max-md:py-1">
                    <PageHeader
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
                        actions={
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setBarcodeOpen(true)}
                            >
                                <ScanBarcode className="size-4" aria-hidden />
                                <LabelText
                                    label={{
                                        key: 'page.lot_serial.barcode_button',
                                        fallback: 'Barcode Lookup',
                                    }}
                                />
                            </Button>
                        }
                    />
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
                            <ProductLotsTab
                                barcodeOpen={barcodeOpen}
                                onBarcodeOpenChange={setBarcodeOpen}
                            />
                        </TabsContent>
                        <TabsContent value={TAB_EXPIRING}>
                            <ExpiringLotsTab />
                        </TabsContent>
                    </Tabs>
                </div>
            </AppLayout>
        </>
    );
}
