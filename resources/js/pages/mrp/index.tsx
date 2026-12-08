'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { FxPageShell } from '@/components/fx/FxPageShell';
import { MrpPlanner } from '@/components/mrp/MrpPlanner';
import type { BreadcrumbItem } from '@/types';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Manufacturing', titleKey: 'menu.manufacturing', href: '#' },
    {
        title: 'MRP Planner',
        titleKey: 'menu.mrp_planner',
        href: '/manufacturing/mrp',
    },
];

export default function MrpPlannerPage() {
    return (
        <FxPageShell
            breadcrumbs={breadcrumbs}
            pageTitle="MRP Planner"
            title={
                <LabelText
                    label={{ key: 'page.mrp.title', fallback: 'MRP Planner' }}
                />
            }
            description={
                <LabelText
                    label={{
                        key: 'page.mrp.description',
                        fallback:
                            'Net material requirements with draft purchase request and production order recommendations.',
                    }}
                />
            }
        >
            <MrpPlanner />
        </FxPageShell>
    );
}
