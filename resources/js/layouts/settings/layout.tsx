import { SettingsShell } from '@/components/common/settings';
import { useTranslation } from '@/contexts/i18n-context';
import { type NavItem } from '@/types';
import { type PropsWithChildren } from 'react';

const sidebarNavItems = (twoFactorTitle: string): NavItem[] => [
    {
        title: 'Profile',
        href: '/settings/profile',
        icon: null,
    },
    {
        title: 'Password',
        href: '/settings/password',
        icon: null,
    },
    {
        title: twoFactorTitle,
        href: '/settings/two-factor',
        icon: null,
    },
    {
        title: 'Appearance',
        href: '/settings/appearance',
        icon: null,
    },
];

export default function SettingsLayout({
    children,
}: Readonly<PropsWithChildren>) {
    const { t } = useTranslation();

    // When server-side rendering, we only render the layout on the client...
    if (globalThis.window === undefined) {
        return null;
    }

    const currentPath = globalThis.window.location.pathname;

    return (
        <SettingsShell
            title="Settings"
            description="Manage your profile and account settings"
            items={sidebarNavItems(t('two_factor.title')).map((item) => ({
                title: item.title,
                href: item.href,
                icon: item.icon,
                active: currentPath === item.href,
            }))}
        >
            {children}
        </SettingsShell>
    );
}
