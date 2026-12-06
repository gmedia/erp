'use client';

import { PageHeader } from '@/components/common/PageHeader';
import { LabelText } from '@/components/common/TranslatedText';
import { LowStockTab } from '@/components/reorder-points/LowStockTab';
import { ReorderPointsTab } from '@/components/reorder-points/ReorderPointsTab';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import AppLayout from '@/layouts/app-layout';
import type { BreadcrumbItem } from '@/types';
import { Helmet } from 'react-helmet-async';
import { useSearchParams } from 'react-router-dom';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Inventory', titleKey: 'menu.inventory', href: '#' },
    {
        title: 'Reorder Points',
        titleKey: 'menu.reorder_points',
        href: '/reorder-points',
    },
];

const TAB_LOW_STOCK = 'low-stock';
const TAB_POINTS = 'points';

export default function ReorderPointsPage() {
    const [searchParams, setSearchParams] = useSearchParams();
    const activeTab =
        searchParams.get('tab') === TAB_LOW_STOCK ? TAB_LOW_STOCK : TAB_POINTS;

    const handleTabChange = (value: string) => {
        const next = new URLSearchParams(searchParams);
        if (value === TAB_POINTS) {
            next.delete('tab');
        } else {
            next.set('tab', value);
        }
        setSearchParams(next, { replace: true });
    };

    return (
        <>
            <Helmet>
                <title>Reorder Points</title>
            </Helmet>
            <AppLayout breadcrumbs={breadcrumbs}>
                <div className="flex w-full flex-col gap-3 p-4 max-md:gap-0.5 max-md:px-2 max-md:py-1">
                    <PageHeader
                        title={
                            <LabelText
                                label={{
                                    key: 'page.reorder_points.title',
                                    fallback: 'Reorder Points',
                                }}
                            />
                        }
                        description={
                            <LabelText
                                label={{
                                    key: 'page.reorder_points.description',
                                    fallback:
                                        'Minimum stock levels per warehouse and product, with low-stock alerts and one-click draft purchase requests.',
                                }}
                            />
                        }
                    />
                    <Tabs value={activeTab} onValueChange={handleTabChange}>
                        <TabsList>
                            <TabsTrigger value={TAB_POINTS}>
                                <LabelText
                                    label={{
                                        key: 'page.reorder_points.tab_points',
                                        fallback: 'Reorder Points',
                                    }}
                                />
                            </TabsTrigger>
                            <TabsTrigger value={TAB_LOW_STOCK}>
                                <LabelText
                                    label={{
                                        key: 'page.reorder_points.tab_low_stock',
                                        fallback: 'Low Stock Alerts',
                                    }}
                                />
                            </TabsTrigger>
                        </TabsList>
                        <TabsContent value={TAB_POINTS}>
                            <ReorderPointsTab />
                        </TabsContent>
                        <TabsContent value={TAB_LOW_STOCK}>
                            <LowStockTab />
                        </TabsContent>
                    </Tabs>
                </div>
            </AppLayout>
        </>
    );
}
