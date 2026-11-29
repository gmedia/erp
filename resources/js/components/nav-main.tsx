import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import {
    SidebarGroup,
    SidebarGroupLabel,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    SidebarMenuSub,
    SidebarMenuSubButton,
    SidebarMenuSubItem,
    useSidebar,
} from '@/components/ui/sidebar';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { useAuth } from '@/contexts/auth-context';
import { useTranslation } from '@/contexts/i18n-context';
import {
    isNavHrefActive,
    pathMatchesNavHref,
    resolveNavPathname,
} from '@/lib/nav-active';
import { type NavItem } from '@/types';
import { ChevronRight } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { Link, useLocation } from 'react-router-dom';

import { Badge } from '@/components/ui/badge';

function collectNavHrefs(items: NavItem[]): string[] {
    const hrefs: string[] = [];

    for (const item of items) {
        if (item.href && item.href !== '#') {
            hrefs.push(item.href);
        }
        if (item.children?.length) {
            for (const child of item.children) {
                if (child.href && child.href !== '#') {
                    hrefs.push(child.href);
                }
            }
        }
    }

    return hrefs;
}

// Item aktif di bawah area fade harus ikut terlihat (W5-12), tanpa tertutup
// header logo (#504 butir 5). Dipakai saat rute berubah dan saat sheet ponsel
// dibuka (#679 butir 5).
function scrollActiveNavIntoView(): void {
    const active = document.querySelector<HTMLElement>(
        '[data-slot="sidebar-content"] [data-active="true"]',
    );
    const container = active?.closest<HTMLElement>(
        '[data-slot="sidebar-content"]',
    );
    const header = document.querySelector<HTMLElement>(
        '[data-slot="sidebar-header"]',
    );
    if (!active || !container || !header) return;

    const activeRect = active.getBoundingClientRect();
    const containerRect = container.getBoundingClientRect();
    const fadeTop = container.dataset.scrolledTop === 'true' ? 24 : 0;
    const safeTop = Math.max(
        containerRect.top + fadeTop,
        header.getBoundingClientRect().bottom,
    );
    const safeBottom = containerRect.bottom;
    if (activeRect.top >= safeTop && activeRect.bottom <= safeBottom) {
        return;
    }

    container.scrollTop +=
        activeRect.top < safeTop
            ? activeRect.top - safeTop
            : activeRect.bottom - safeBottom;
}

export function NavMain({ items = [] }: Readonly<{ items: NavItem[] }>) {
    const { pendingApprovalsCount } = useAuth();
    const location = useLocation();
    const pendingCount = pendingApprovalsCount || 0;
    const { t } = useTranslation();
    const { isMobile, openMobile, setOpenMobile } = useSidebar();
    const [openGroup, setOpenGroup] = useState<string | null>(null);

    const allHrefs = useMemo(() => collectNavHrefs(items), [items]);

    // Grup yang memuat halaman aktif, dipakai akordeon satu-buka di ponsel.
    const activeGroupTitle = useMemo(() => {
        const resolved = resolveNavPathname(location.pathname);
        return (
            items.find((item) =>
                item.children?.some((child) =>
                    pathMatchesNavHref(resolved, child.href),
                ),
            )?.title ?? null
        );
    }, [items, location.pathname]);

    const closeOnNavigate = () => {
        if (isMobile) setOpenMobile(false);
    };

    useEffect(() => {
        const frame = requestAnimationFrame(scrollActiveNavIntoView);
        return () => cancelAnimationFrame(frame);
    }, [location.pathname]);

    // Saat sheet ponsel dibuka: buka grup halaman aktif lalu gulir item aktif
    // ke tampilan setelah konten akordeon selesai dirender (#679 butir 5).
    useEffect(() => {
        if (!isMobile || !openMobile) return;
        setOpenGroup(activeGroupTitle);
        const timer = window.setTimeout(scrollActiveNavIntoView, 120);
        return () => window.clearTimeout(timer);
    }, [isMobile, openMobile, activeGroupTitle]);

    return (
        <SidebarGroup className="px-2 py-0">
            <SidebarGroupLabel>{t('nav.platform')}</SidebarGroupLabel>
            <SidebarMenu>
                {items.map((item) =>
                    item.children && item.children.length > 0 ? (
                        <Collapsible
                            key={item.title}
                            asChild
                            className="group/collapsible"
                            {...(isMobile
                                ? {
                                      open: openGroup === item.title,
                                      onOpenChange: (open: boolean) =>
                                          setOpenGroup(
                                              open ? item.title : null,
                                          ),
                                  }
                                : {
                                      defaultOpen: item.children.some((child) =>
                                          pathMatchesNavHref(
                                              resolveNavPathname(
                                                  location.pathname,
                                              ),
                                              child.href,
                                          ),
                                      ),
                                  })}
                        >
                            <SidebarMenuItem>
                                <CollapsibleTrigger asChild>
                                    <SidebarMenuButton
                                        size="sm"
                                        tooltip={{ children: item.title }}
                                    >
                                        {item.icon && <item.icon />}
                                        <span className="min-w-0 flex-1 md:truncate">
                                            {item.title}
                                        </span>
                                        <ChevronRight className="ml-auto size-4 shrink-0 transition-transform duration-200 group-data-[state=open]/collapsible:rotate-90" />
                                    </SidebarMenuButton>
                                </CollapsibleTrigger>
                                <CollapsibleContent>
                                    <SidebarMenuSub>
                                        {item.children.map((subItem) => {
                                            const subButton = (
                                                <SidebarMenuSubButton
                                                    asChild
                                                    size="sm"
                                                    isActive={isNavHrefActive(
                                                        location.pathname,
                                                        subItem.href,
                                                        allHrefs,
                                                    )}
                                                >
                                                    <Link
                                                        to={subItem.href}
                                                        onClick={
                                                            closeOnNavigate
                                                        }
                                                    >
                                                        {subItem.icon && (
                                                            <subItem.icon />
                                                        )}
                                                        <span className="min-w-0 flex-1 md:truncate">
                                                            {subItem.title}
                                                        </span>
                                                        {subItem.href ===
                                                            '/my-approvals' &&
                                                            pendingCount >
                                                                0 && (
                                                                <Badge
                                                                    variant="destructive-soft"
                                                                    className="ml-auto flex h-5 min-w-5 shrink-0 items-center justify-center rounded-full px-1 text-[10px]"
                                                                >
                                                                    {
                                                                        pendingCount
                                                                    }
                                                                </Badge>
                                                            )}
                                                    </Link>
                                                </SidebarMenuSubButton>
                                            );

                                            return (
                                                <SidebarMenuSubItem
                                                    key={subItem.title}
                                                >
                                                    {isMobile ? (
                                                        subButton
                                                    ) : (
                                                        <Tooltip>
                                                            <TooltipTrigger
                                                                asChild
                                                            >
                                                                {subButton}
                                                            </TooltipTrigger>
                                                            <TooltipContent
                                                                side="right"
                                                                align="center"
                                                            >
                                                                {subItem.title}
                                                            </TooltipContent>
                                                        </Tooltip>
                                                    )}
                                                </SidebarMenuSubItem>
                                            );
                                        })}
                                    </SidebarMenuSub>
                                </CollapsibleContent>
                            </SidebarMenuItem>
                        </Collapsible>
                    ) : (
                        <SidebarMenuItem key={item.title}>
                            <SidebarMenuButton
                                asChild
                                size="sm"
                                isActive={isNavHrefActive(
                                    location.pathname,
                                    item.href,
                                    allHrefs,
                                )}
                                tooltip={{ children: item.title }}
                            >
                                <Link to={item.href} onClick={closeOnNavigate}>
                                    {item.icon && <item.icon />}
                                    <span className="min-w-0 flex-1 md:truncate">
                                        {item.title}
                                    </span>
                                    {item.href === '/my-approvals' &&
                                        pendingCount > 0 && (
                                            <Badge
                                                variant="destructive-soft"
                                                className="ml-auto flex h-5 min-w-5 shrink-0 items-center justify-center rounded-full px-1 text-[10px]"
                                            >
                                                {pendingCount}
                                            </Badge>
                                        )}
                                </Link>
                            </SidebarMenuButton>
                        </SidebarMenuItem>
                    ),
                )}
            </SidebarMenu>
        </SidebarGroup>
    );
}
