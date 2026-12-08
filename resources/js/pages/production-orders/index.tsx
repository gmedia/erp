'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { FxPageShell } from '@/components/fx/FxPageShell';
import { ProductionOrderSummaryCards } from '@/components/production-orders/ProductionOrderSummaryCards';
import { ProductionOrdersList } from '@/components/production-orders/ProductionOrdersList';
import type { BreadcrumbItem } from '@/types';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Manufacturing', titleKey: 'menu.manufacturing', href: '#' },
    {
        title: 'Production Orders',
        titleKey: 'menu.manufacturing_production_orders',
        href: '/manufacturing/production-orders',
    },
];

export default function ProductionOrdersPage() {
    return (
        <FxPageShell
            breadcrumbs={breadcrumbs}
            pageTitle="Production Orders"
            title={
                <LabelText
                    label={{
                        key: 'page.production_orders.title',
                        fallback: 'Production Orders',
                    }}
                />
            }
            description={
                <LabelText
                    label={{
                        key: 'page.production_orders.description',
                        fallback:
                            'Plan from a BOM, release, issue materials, record output and review cost variance.',
                    }}
                />
            }
        >
            <ProductionOrderSummaryCards />
            <ProductionOrdersList />
        </FxPageShell>
    );
}
