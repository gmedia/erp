'use client';

import type { ReactNode } from 'react';
import { Helmet } from 'react-helmet-async';

import { PageHeader } from '@/components/common/PageHeader';
import {
    LabelText,
    labelFallbackText,
    type TranslatableLabel,
} from '@/components/common/TranslatedText';
import AppLayout from '@/layouts/app-layout';
import type { BreadcrumbItem } from '@/types';

type CrmPageShellProps = {
    title: TranslatableLabel;
    description?: TranslatableLabel;
    breadcrumbs: BreadcrumbItem[];
    actions?: ReactNode;
    children: ReactNode;
};

/** Kerangka halaman CRM untuk tampilan non-tabel (mis. Kanban); tata letak sama dengan DataTablePage. */
export function CrmPageShell({
    title,
    description,
    breadcrumbs,
    actions,
    children,
}: Readonly<CrmPageShellProps>) {
    return (
        <>
            <Helmet>
                <title>{labelFallbackText(title)}</title>
            </Helmet>
            <AppLayout breadcrumbs={breadcrumbs}>
                <div className="flex w-full min-w-0 flex-col gap-3 overflow-x-auto p-4 max-md:gap-0.5 max-md:px-2 max-md:py-1">
                    <PageHeader
                        title={<LabelText label={title} />}
                        description={
                            description ? (
                                <LabelText label={description} />
                            ) : undefined
                        }
                        actions={actions}
                    />
                    {children}
                </div>
            </AppLayout>
        </>
    );
}
