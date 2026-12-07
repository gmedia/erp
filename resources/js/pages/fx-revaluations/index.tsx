'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { FxRevaluationsTab } from '@/components/fx-revaluations/FxRevaluationsTab';
import { FxPageShell } from '@/components/fx/FxPageShell';
import type { BreadcrumbItem } from '@/types';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Accounting', titleKey: 'menu.accounting', href: '#' },
    {
        title: 'FX Revaluations',
        titleKey: 'menu.fx_revaluations',
        href: '/fx-revaluations',
    },
];

export default function FxRevaluationsPage() {
    return (
        <FxPageShell
            breadcrumbs={breadcrumbs}
            pageTitle="FX Revaluations"
            title={
                <LabelText
                    label={{
                        key: 'page.fx_revaluations.title',
                        fallback: 'FX Revaluations',
                    }}
                />
            }
            description={
                <LabelText
                    label={{
                        key: 'page.fx_revaluations.description',
                        fallback:
                            'Period-end revaluation of open foreign-currency AR and AP, with optional automatic reversal.',
                    }}
                />
            }
        >
            <FxRevaluationsTab />
        </FxPageShell>
    );
}
