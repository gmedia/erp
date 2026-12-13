import { AppContent } from '@/components/app-content';
import { AppShell } from '@/components/app-shell';
import { AppSidebar } from '@/components/app-sidebar';
import { AppSidebarHeader } from '@/components/app-sidebar-header';
import { MobileNativeBehavior } from '@/components/mobile-app/MobileNativeBehavior';
import { MobileUpdatePrompt } from '@/components/mobile-app/MobileUpdatePrompt';
import { OfflineSyncBootstrap } from '@/components/offline/OfflineSyncBootstrap';
import { AppI18nProvider } from '@/contexts/i18n-context';
import { type BreadcrumbItem } from '@/types';
import { type PropsWithChildren } from 'react';

export default function AppSidebarLayout({
    children,
    breadcrumbs = [],
}: PropsWithChildren<{ breadcrumbs?: BreadcrumbItem[] }>) {
    return (
        <AppI18nProvider>
            <AppShell variant="sidebar">
                <AppSidebar />
                <OfflineSyncBootstrap />
                <AppContent
                    variant="sidebar"
                    className="overflow-x-clip pb-[var(--safe-area-bottom)]"
                >
                    <AppSidebarHeader breadcrumbs={breadcrumbs} />
                    <MobileUpdatePrompt />
                    <MobileNativeBehavior />
                    {children}
                </AppContent>
            </AppShell>
        </AppI18nProvider>
    );
}
