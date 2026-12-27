import { AssistantDrawerTrigger } from '@/components/assistant/AssistantDrawerTrigger';
import { Breadcrumbs } from '@/components/breadcrumbs';
import { EntitySwitcher } from '@/components/companies/EntitySwitcher';
import { NotificationBell } from '@/components/notifications/NotificationBell';
import { SyncStatusIndicator } from '@/components/offline/SyncStatusIndicator';
import { SidebarTrigger } from '@/components/ui/sidebar';
import { cn } from '@/lib/utils';
import { type BreadcrumbItem as BreadcrumbItemType } from '@/types';

export function AppSidebarHeader({
    breadcrumbs = [],
}: Readonly<{
    breadcrumbs?: BreadcrumbItemType[];
}>) {
    return (
        <header
            className={cn(
                'sticky top-0 z-[45] flex shrink-0 items-center gap-2 border-b border-sidebar-border/50',
                'bg-background transition-[width,height] ease-linear',
                'h-[calc(4rem_+_var(--safe-area-top))] pt-[var(--safe-area-top)]',
                'pr-[max(1.5rem,var(--safe-area-right))] pl-[max(1.5rem,var(--safe-area-left))]',
                'md:pr-[max(1rem,var(--safe-area-right))] md:pl-[max(1rem,var(--safe-area-left))]',
                'group-has-data-[collapsible=icon]/sidebar-wrapper:h-[calc(3rem_+_var(--safe-area-top))]',
            )}
        >
            <div className="flex min-w-0 flex-1 items-center gap-2">
                <SidebarTrigger className="-ml-1 shrink-0" />
                <Breadcrumbs breadcrumbs={breadcrumbs} />
            </div>
            <div className="ml-auto flex shrink-0 items-center gap-2">
                <SyncStatusIndicator />
                <EntitySwitcher />
                <NotificationBell />
                <AssistantDrawerTrigger />
            </div>
        </header>
    );
}
