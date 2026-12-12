'use client';

import { PageHeader } from '@/components/common/PageHeader';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { Plus } from 'lucide-react';
import type { ReactNode } from 'react';
import { Helmet } from 'react-helmet-async';

export function ManufacturingPageShell({
    title,
    description,
    meta,
    actions,
    addLabel,
    onAdd,
    canCreate = true,
    children,
}: Readonly<{
    title: string;
    description?: string;
    meta?: ReactNode;
    actions?: ReactNode;
    addLabel?: string;
    onAdd?: () => void;
    canCreate?: boolean;
    children: ReactNode;
}>) {
    const headerActions =
        actions ??
        (addLabel !== undefined && onAdd !== undefined ? (
            <Button onClick={onAdd} disabled={!canCreate}>
                <Plus className="size-3.5" />
                {addLabel}
            </Button>
        ) : undefined);

    return (
        <AppLayout>
            <Helmet>
                <title>{title}</title>
            </Helmet>

            <div className="space-y-6 p-4 md:p-6">
                <PageHeader
                    title={title}
                    description={description}
                    meta={meta}
                    actions={headerActions}
                />
                {children}
            </div>
        </AppLayout>
    );
}
