import { NavFooter } from '@/components/nav-footer';
import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    useSidebar,
} from '@/components/ui/sidebar';
import { useTranslation } from '@/contexts/i18n-context';
import { getIcon } from '@/lib/icon-map';
import { cn } from '@/lib/utils';

import { useAuth } from '@/contexts/auth-context';
import {
    rememberSidebarScroll,
    restoreSidebarScroll,
} from '@/lib/sidebar-scroll';
import { type NavItem } from '@/types';
import { Search, X } from 'lucide-react';
import { useEffect, useLayoutEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import AppLogo from './app-logo';

interface SidebarMenuNode {
    name: string;
    display_name: string;
    icon: string | null;
    url: string | null;
    children?: SidebarMenuNode[];
}

export function AppSidebar() {
    const { t } = useTranslation();
    const { menus } = useAuth();
    const { isMobile, openMobile, setOpenMobile } = useSidebar();
    const [searchQuery, setSearchQuery] = useState('');

    useEffect(() => {
        if (!openMobile) setSearchQuery('');
    }, [openMobile]);

    useLayoutEffect(() => {
        const el = document.querySelector<HTMLElement>(
            '[data-sidebar="content"]',
        );
        if (!el) return;
        restoreSidebarScroll(el);
        const syncScrolledTop = () => {
            el.dataset.scrolledTop = String(el.scrollTop > 0);
        };
        const onScroll = () => {
            rememberSidebarScroll(el);
            syncScrolledTop();
        };
        syncScrolledTop();
        el.addEventListener('scroll', onScroll, { passive: true });
        return () => el.removeEventListener('scroll', onScroll);
    }, [menus]);

    const menuTitle = (name: string, displayName: string): string => {
        const key = `menu.${name}`;
        const translated = t(key);
        return translated === key ? displayName : translated;
    };

    const mapMenuToNavItem = (menu: SidebarMenuNode): NavItem => ({
        title: menuTitle(menu.name, menu.display_name),
        href: menu.url ?? '#',
        icon: getIcon(menu.icon),
        children: menu.children?.length
            ? menu.children.map(mapMenuToNavItem)
            : undefined,
    });

    const mainNavItems: NavItem[] = menus.map(mapMenuToNavItem);

    const footerNavItems: NavItem[] = [];

    return (
        <Sidebar collapsible="icon" variant="inset">
            <SidebarHeader className="max-md:flex-row max-md:items-center max-md:justify-between">
                <SidebarMenu className="min-w-0 flex-1">
                    <SidebarMenuItem>
                        <SidebarMenuButton size="lg" asChild>
                            <Link
                                to="/dashboard"
                                onClick={() => {
                                    if (isMobile) setOpenMobile(false);
                                }}
                            >
                                <AppLogo />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
                {isMobile && (
                    <Button
                        variant="ghost"
                        size="icon"
                        aria-label={t('shell.close_menu')}
                        className="size-11 shrink-0"
                        onClick={() => setOpenMobile(false)}
                    >
                        <X className="size-5" />
                    </Button>
                )}
            </SidebarHeader>

            {isMobile && (
                <div className="px-4 pt-1 pb-2">
                    <div className="relative">
                        <Search
                            aria-hidden="true"
                            className={cn(
                                'pointer-events-none absolute top-1/2 left-2.5 size-4',
                                '-translate-y-1/2 text-muted-foreground',
                            )}
                        />
                        <Input
                            type="text"
                            value={searchQuery}
                            onChange={(event) =>
                                setSearchQuery(event.target.value)
                            }
                            placeholder={t('shell.search_menu')}
                            aria-label={t('shell.search_menu')}
                            autoComplete="off"
                            className="h-11 pr-9 pl-8 text-sm"
                        />
                        {searchQuery.length > 0 && (
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                aria-label={t('shell.clear_search')}
                                className="absolute top-1/2 right-1 size-8 -translate-y-1/2"
                                onClick={() => setSearchQuery('')}
                            >
                                <X className="size-4" />
                            </Button>
                        )}
                    </div>
                </div>
            )}

            <SidebarContent>
                <NavMain
                    items={mainNavItems}
                    searchQuery={searchQuery}
                    onSearchChange={setSearchQuery}
                />
            </SidebarContent>

            <SidebarFooter>
                {!isMobile && (
                    <NavFooter items={footerNavItems} className="mt-auto" />
                )}
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}
