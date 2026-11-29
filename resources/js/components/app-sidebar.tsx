import { NavFooter } from '@/components/nav-footer';
import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import { Button } from '@/components/ui/button';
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

import { useAuth } from '@/contexts/auth-context';
import {
    rememberSidebarScroll,
    restoreSidebarScroll,
} from '@/lib/sidebar-scroll';
import { type NavItem } from '@/types';
import { X } from 'lucide-react';
import { useLayoutEffect } from 'react';
import { Link } from 'react-router-dom';
import AppLogo from './app-logo';

export function AppSidebar() {
    const { t } = useTranslation();
    const { menus } = useAuth();
    const { isMobile, setOpenMobile } = useSidebar();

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

    const mainNavItems: NavItem[] = menus.map((menu) => ({
        title: menuTitle(menu.name, menu.display_name),
        href: menu.url ?? '#',
        icon: getIcon(menu.icon),
        children: menu.children?.map((child) => ({
            title: menuTitle(child.name, child.display_name),
            href: child.url ?? '#',
            icon: getIcon(child.icon),
        })),
    }));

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

            <SidebarContent>
                <NavMain items={mainNavItems} />
            </SidebarContent>

            <SidebarFooter>
                <NavFooter items={footerNavItems} className="mt-auto" />
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}
