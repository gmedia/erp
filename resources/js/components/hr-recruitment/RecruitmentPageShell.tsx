'use client';

import type { ReactNode } from 'react';
import { Helmet } from 'react-helmet-async';

import { PageHeader } from '@/components/common/PageHeader';
import {
    type RecruitmentSection,
    RecruitmentTabs,
} from '@/components/hr-recruitment/RecruitmentTabs';
import AppLayout from '@/layouts/app-layout';

export type RecruitmentPageShellProps = Readonly<{
    active: RecruitmentSection;
    title: string;
    description: string;
    action?: ReactNode;
    children: ReactNode;
}>;

/**
 * Shared chrome for recruitment list pages: layout, document title,
 * page header with primary action, and section tabs. Page-specific
 * toolbars and content are passed as children.
 */
export function RecruitmentPageShell({
    active,
    title,
    description,
    action,
    children,
}: RecruitmentPageShellProps) {
    return (
        <AppLayout>
            <Helmet>
                <title>{title}</title>
            </Helmet>

            <div className="space-y-6 p-4 md:p-6">
                <PageHeader
                    title={title}
                    description={description}
                    actions={action}
                />

                <RecruitmentTabs active={active} />

                {children}
            </div>
        </AppLayout>
    );
}
