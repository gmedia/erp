'use client';

import { PageHeader } from '@/components/common/PageHeader';
import AppLayout from '@/layouts/app-layout';
import type { BreadcrumbItem } from '@/types';
import type { ReactNode } from 'react';
import { Helmet } from 'react-helmet-async';

interface FxPageShellProps {
    breadcrumbs: BreadcrumbItem[];
    pageTitle: string;
    title: ReactNode;
    description: ReactNode;
    actions?: ReactNode;
    children: ReactNode;
}

/** Scaffold bersama halaman FX: judul, breadcrumb, dan area aksi di header. */
export function FxPageShell({
    breadcrumbs,
    pageTitle,
    title,
    description,
    actions,
    children,
}: Readonly<FxPageShellProps>) {
    return (
        <>
            <Helmet>
                <title>{pageTitle}</title>
            </Helmet>
            <AppLayout breadcrumbs={breadcrumbs}>
                <div className="flex w-full flex-col gap-3 p-4 max-md:gap-0.5 max-md:px-2 max-md:py-1">
                    <PageHeader
                        title={title}
                        description={description}
                        actions={actions}
                    />
                    {children}
                </div>
            </AppLayout>
        </>
    );
}
