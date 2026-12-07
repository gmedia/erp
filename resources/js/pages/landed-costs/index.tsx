'use client';

import { PageHeader } from '@/components/common/PageHeader';
import { LabelText } from '@/components/common/TranslatedText';
import { LandedCostsList } from '@/components/landed-costs/LandedCostsList';
import AppLayout from '@/layouts/app-layout';
import type { BreadcrumbItem } from '@/types';
import { Helmet } from 'react-helmet-async';
import { useSearchParams } from 'react-router-dom';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Inventory', titleKey: 'menu.inventory', href: '#' },
    {
        title: 'Landed Costs',
        titleKey: 'menu.landed_costs',
        href: '/landed-costs',
    },
];

export default function LandedCostsPage() {
    const [searchParams] = useSearchParams();
    const goodsReceiptId = searchParams.get('goods_receipt_id') ?? '';

    return (
        <>
            <Helmet>
                <title>Landed Costs</title>
            </Helmet>
            <AppLayout breadcrumbs={breadcrumbs}>
                <div className="flex w-full flex-col gap-3 p-4 max-md:gap-0.5 max-md:px-2 max-md:py-1">
                    <PageHeader
                        title={
                            <LabelText
                                label={{
                                    key: 'page.landed_costs.title',
                                    fallback: 'Landed Costs',
                                }}
                            />
                        }
                        description={
                            <LabelText
                                label={{
                                    key: 'page.landed_costs.description',
                                    fallback:
                                        'Additional costs allocated proportionally to goods receipt items, split between inventory and cost of goods sold.',
                                }}
                            />
                        }
                    />
                    <LandedCostsList
                        key={goodsReceiptId}
                        initialGoodsReceiptId={goodsReceiptId}
                    />
                </div>
            </AppLayout>
        </>
    );
}
