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
            hrefs.push(...collectNavHrefs(item.children));
        }
    }

    return hrefs;
}

function navItemContainsHref(item: NavItem, pathname: string): boolean {
    if (
        item.href &&
        item.href !== '#' &&
        pathMatchesNavHref(pathname, item.href)
    ) {
        return true;
    }

    return (
        item.children?.some((child) => navItemContainsHref(child, pathname)) ??
        false
    );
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

function collectSearchResults(
    items: NavItem[],
    normalizedSearch: string,
    defaultGroupTitle: string,
    parentKey = '',
    parentGroupTitle?: string,
): NavSearchResult[] {
    const results: NavSearchResult[] = [];

    items.forEach((item, index) => {
        const key = `${parentKey}${index}-${item.title}`;
        const isNavigable = Boolean(item.href && item.href !== '#');
        const groupTitle = parentGroupTitle ?? defaultGroupTitle;

        if (
            isNavigable &&
            normalizeSearch(item.title).includes(normalizedSearch)
        ) {
            results.push({
                key,
                title: item.title,
                href: item.href,
                groupTitle,
                icon: item.icon,
            });
        }

        if (item.children?.length) {
            results.push(
                ...collectSearchResults(
                    item.children,
                    normalizedSearch,
                    defaultGroupTitle,
                    `${key}/`,
                    parentGroupTitle ?? item.title,
                ),
            );
        }
    });

    return results;
}

function NavSubItems({
    items,
    pathname,
    allHrefs,
    isMobile,
    pendingCount,
    onNavigate,
}: Readonly<{
    items: NavItem[];
    pathname: string;
    allHrefs: string[];
    isMobile: boolean;
    pendingCount: number;
    onNavigate: () => void;
}>) {
    const resolvedPathname = resolveNavPathname(pathname);

    return (
        <>
            {items.map((item, index) => {
                const key = `${item.title}-${index}`;
                const hasChildren = Boolean(item.children?.length);

                if (hasChildren) {
                    return (
                        <Collapsible
                            key={key}
                            asChild
                            className="group/collapsible"
                            defaultOpen={item.children!.some((child) =>
                                navItemContainsHref(child, resolvedPathname),
                            )}
                        >
                            <SidebarMenuSubItem>
                                <CollapsibleTrigger asChild>
                                    <SidebarMenuSubButton asChild size="sm">
                                        <button type="button">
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
                                        </button>
                                    </SidebarMenuSubButton>
                                </CollapsibleTrigger>
                                <CollapsibleContent>
                                    <SidebarMenuSub>
                                        <NavSubItems
                                            items={item.children!}
                                            pathname={pathname}
                                            allHrefs={allHrefs}
                                            isMobile={isMobile}
                                            pendingCount={pendingCount}
                                            onNavigate={onNavigate}
                                        />
                                    </SidebarMenuSub>
                                </CollapsibleContent>
                            </SidebarMenuSubItem>
                        </Collapsible>
                    );
                }

                const subButton = (
                    <SidebarMenuSubButton
                        asChild
                        size="sm"
                        isActive={isNavHrefActive(
                            pathname,
                            item.href,
                            allHrefs,
                        )}
                    >
                        <Link to={item.href} onClick={onNavigate}>
                            {item.icon && <item.icon />}
                            <span className="min-w-0 flex-1 md:truncate">
                                {item.title}
                            </span>
                            {item.href === '/my-approvals' &&
                                pendingCount > 0 && (
                                    <Badge
                                        variant="destructive-soft"
                                        className={approvalBadgeClassName}
                                    >
                                        {pendingCount}
                                    </Badge>
                                )}
                        </Link>
                    </SidebarMenuSubButton>
                );

                return (
                    <SidebarMenuSubItem key={key}>
                        {isMobile ? (
                            subButton
                        ) : (
                            <Tooltip>
                                <TooltipTrigger asChild>
                                    {subButton}
                                </TooltipTrigger>
                                <TooltipContent side="right" align="center">
                                    {item.title}
                                </TooltipContent>
                            </Tooltip>
                        )}
                    </SidebarMenuSubItem>
                );
            })}
        </>
    );
}

// Item aktif di bawah area fade harus ikut terlihat (W5-12), tanpa tertutup
// header logo (#504 butir 5). Dipakai saat rute berubah dan saat sheet ponsel
// dibuka (#679 butir 5). Sisakan napas 8px di atas dan hormati fade bawah 12px
// agar item aktif tidak menempel pada header/footer (#1913).
const SIDEBAR_TOP_FADE_PX = 24;
const SIDEBAR_TOP_PADDING_PX = 8;
const SIDEBAR_BOTTOM_FADE_PX = 12;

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
    const fadeTop = container.scrollTop > 0 ? SIDEBAR_TOP_FADE_PX : 0;
    const safeTop =
        Math.max(
            containerRect.top + fadeTop,
            header.getBoundingClientRect().bottom,
        ) + SIDEBAR_TOP_PADDING_PX;
    const safeBottom = containerRect.bottom - SIDEBAR_BOTTOM_FADE_PX;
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
    const resolvedPathname = useMemo(
        () => resolveNavPathname(location.pathname),
        [location.pathname],
    );

    // Pencarian menu ponsel: hanya entri yang benar-benar bernavigasi, sehingga
    // setiap hasil bisa diketuk untuk pindah halaman lalu menutup sheet (#679).
    const searchResults = useMemo<NavSearchResult[]>(() => {
        if (!normalizedSearch) return [];

        return collectSearchResults(items, normalizedSearch, t('nav.platform'));
    }, [items, normalizedSearch, t]);

    // Grup yang memuat halaman aktif, dipakai akordeon satu-buka di ponsel.
    const activeGroupTitle = useMemo(() => {
        return (
            items.find((item) =>
                item.children?.some((child) =>
                    navItemContainsHref(child, resolvedPathname),
                ),
            )?.title ?? null
        );
    }, [items, resolvedPathname]);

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
        <SidebarGroup className="px-2 py-2">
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
                                          navItemContainsHref(
                                              child,
                                              resolvedPathname,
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
                                        <NavSubItems
                                            items={item.children}
                                            pathname={location.pathname}
                                            allHrefs={allHrefs}
                                            isMobile={isMobile}
                                            pendingCount={pendingCount}
                                            onNavigate={closeOnNavigate}
                                        />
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
