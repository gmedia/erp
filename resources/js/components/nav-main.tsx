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
import { cn } from '@/lib/utils';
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

function normalizeSearch(value: string): string {
    return value.trim().replace(/\s+/g, ' ').toLowerCase();
}

const approvalBadgeClassName = cn(
    'ml-auto flex h-5 min-w-5 shrink-0 items-center justify-center',
    'rounded-full px-1 text-[10px]',
);

interface NavSearchResult {
    key: string;
    title: string;
    href: string;
    groupTitle: string;
    icon?: NavItem['icon'];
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

export function NavMain({
    items = [],
    searchQuery,
    onSearchChange,
}: Readonly<{
    items: NavItem[];
    searchQuery: string;
    onSearchChange: (value: string) => void;
}>) {
    const { pendingApprovalsCount } = useAuth();
    const location = useLocation();
    const pendingCount = pendingApprovalsCount || 0;
    const { t } = useTranslation();
    const { isMobile, openMobile, setOpenMobile } = useSidebar();
    const [openGroup, setOpenGroup] = useState<string | null>(null);

    const allHrefs = useMemo(() => collectNavHrefs(items), [items]);
    const normalizedSearch = normalizeSearch(searchQuery);
    const isSearching = normalizedSearch.length > 0;

    // Pencarian menu ponsel: hanya entri yang benar-benar bernavigasi, sehingga
    // setiap hasil bisa diketuk untuk pindah halaman lalu menutup sheet (#679).
    const searchResults = useMemo<NavSearchResult[]>(() => {
        if (!normalizedSearch) return [];

        const results: NavSearchResult[] = [];

        for (const item of items) {
            const isNavigable = Boolean(item.href && item.href !== '#');
            if (
                isNavigable &&
                !item.children?.length &&
                normalizeSearch(item.title).includes(normalizedSearch)
            ) {
                results.push({
                    key: `item-${item.title}`,
                    title: item.title,
                    href: item.href,
                    groupTitle: t('nav.platform'),
                    icon: item.icon,
                });
            }

            for (const child of item.children ?? []) {
                if (!child.href || child.href === '#') continue;
                if (!normalizeSearch(child.title).includes(normalizedSearch)) {
                    continue;
                }

                results.push({
                    key: `child-${item.title}-${child.title}`,
                    title: child.title,
                    href: child.href,
                    groupTitle: item.title,
                    icon: child.icon ?? item.icon,
                });
            }
        }

        return results;
    }, [items, normalizedSearch, t]);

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

    const handleSearchResultClick = () => {
        onSearchChange('');
        closeOnNavigate();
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
            <SidebarGroupLabel>
                {isSearching ? t('shell.search_results') : t('nav.platform')}
            </SidebarGroupLabel>
            {isSearching && (
                <SidebarMenu>
                    {searchResults.length === 0 ? (
                        <div
                            role="status"
                            className="px-2 py-6 text-center text-sm text-muted-foreground"
                        >
                            {t('shell.menu_not_found')}
                        </div>
                    ) : (
                        searchResults.map((result) => {
                            const ResultIcon = result.icon;

                            return (
                                <SidebarMenuItem key={result.key}>
                                    <SidebarMenuButton
                                        asChild
                                        size="sm"
                                        isActive={isNavHrefActive(
                                            location.pathname,
                                            result.href,
                                            allHrefs,
                                        )}
                                    >
                                        <Link
                                            to={result.href}
                                            onClick={handleSearchResultClick}
                                        >
                                            {ResultIcon && <ResultIcon />}
                                            <span className="flex min-w-0 flex-1 flex-col items-start">
                                                <span className="w-full min-w-0 truncate">
                                                    {result.title}
                                                </span>
                                                <span className="w-full min-w-0 truncate text-xs text-muted-foreground">
                                                    {result.groupTitle}
                                                </span>
                                            </span>
                                        </Link>
                                    </SidebarMenuButton>
                                </SidebarMenuItem>
                            );
                        })
                    )}
                </SidebarMenu>
            )}
            <SidebarMenu className={isSearching ? 'hidden' : undefined}>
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
                                        <ChevronRight
                                            className={cn(
                                                'ml-auto size-4 shrink-0 transition-transform duration-200',
                                                'group-data-[state=open]/collapsible:rotate-90',
                                            )}
                                        />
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
                                                                    className={
                                                                        approvalBadgeClassName
                                                                    }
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
                                                className={
                                                    approvalBadgeClassName
                                                }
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
