'use client';

import { BomSummaryCards } from '@/components/boms/BomSummaryCards';
import { BomsList } from '@/components/boms/BomsList';
import { LabelText } from '@/components/common/TranslatedText';
import { FxPageShell } from '@/components/fx/FxPageShell';
import type { BreadcrumbItem } from '@/types';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Manufacturing', titleKey: 'menu.manufacturing', href: '#' },
    {
        title: 'Bill of Materials',
        titleKey: 'menu.manufacturing_boms',
        href: '/manufacturing/boms',
    },
];

export default function BomsPage() {
    return (
        <FxPageShell
            breadcrumbs={breadcrumbs}
            pageTitle="Bill of Materials"
            title={
                <LabelText
                    label={{
                        key: 'page.boms.title',
                        fallback: 'Bill of Materials',
                    }}
                />
            }
            description={
                <LabelText
                    label={{
                        key: 'page.boms.description',
                        fallback:
                            'Versioned multi-level BOMs with component explosion and cost roll-up.',
                    }}
                />
            }
        >
            <BomSummaryCards />
            <BomsList />
        </FxPageShell>
    );
}
