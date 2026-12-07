'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { LotSerialPageShell } from '@/components/lot-serial/LotSerialPageShell';
import { ProductSerialsTab } from '@/components/lot-serial/ProductSerialsTab';
import type { BreadcrumbItem } from '@/types';
import { useState } from 'react';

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
        <LotSerialPageShell
            breadcrumbs={breadcrumbs}
            pageTitle="Serial Numbers"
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
            barcodeOpen={barcodeOpen}
            onBarcodeOpenChange={setBarcodeOpen}
        >
            <ProductSerialsTab />
        </LotSerialPageShell>
    );
}
