'use client';

import { PageHeader } from '@/components/common/PageHeader';
import { LabelText } from '@/components/common/TranslatedText';
import { ProductSerialsTab } from '@/components/lot-serial/ProductSerialsTab';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import type { BreadcrumbItem } from '@/types';
import { ScanBarcode } from 'lucide-react';
import { useState } from 'react';
import { Helmet } from 'react-helmet-async';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Inventory', titleKey: 'menu.inventory', href: '#' },
    {
        title: 'Serial Numbers',
        titleKey: 'menu.product_serials',
        href: '/product-serials',
    },
];

export default function ProductSerialsPage() {
    const [barcodeOpen, setBarcodeOpen] = useState(false);

    return (
        <>
            <Helmet>
                <title>Serial Numbers</title>
            </Helmet>
            <AppLayout breadcrumbs={breadcrumbs}>
                <div className="flex w-full flex-col gap-3 p-4 max-md:gap-0.5 max-md:px-2 max-md:py-1">
                    <PageHeader
                        title={
                            <LabelText
                                label={{
                                    key: 'page.product_serials.title',
                                    fallback: 'Serial Numbers',
                                }}
                            />
                        }
                        description={
                            <LabelText
                                label={{
                                    key: 'page.product_serials.description',
                                    fallback:
                                        'Individually tracked units with status, warranty, and stock movement history.',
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
                    <ProductSerialsTab
                        barcodeOpen={barcodeOpen}
                        onBarcodeOpenChange={setBarcodeOpen}
                    />
                </div>
            </AppLayout>
        </>
    );
}
