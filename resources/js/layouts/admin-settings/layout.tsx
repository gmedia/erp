import { SettingsShell } from '@/components/common/settings';
import { useTranslation } from '@/contexts/i18n-context';
import { type PropsWithChildren } from 'react';

interface AdminSettingsLayoutProps extends PropsWithChildren {
    currentGroup?: string;
}

interface AdminSettingsNavItem {
    titleKey: string;
    href: string;
    icon: null;
}

const sidebarNavItems: AdminSettingsNavItem[] = [
    {
        titleKey: 'admin.tabs.general',
        href: '/admin-settings',
        icon: null,
    },
    {
        titleKey: 'admin.tabs.regional',
        href: '/admin-settings?group=regional',
        icon: null,
    },
    {
        titleKey: 'admin.tabs.smtp',
        href: '/admin-settings?group=smtp',
        icon: null,
    },
    {
        titleKey: 'payment_reminder.ui.tab',
        href: '/admin-settings?group=payment_reminder',
        icon: null,
    },
    {
        titleKey: 'personal_data.settings.tab',
        href: '/admin-settings?group=personal_data',
        icon: null,
    },
    {
        titleKey: 'sales_backorder.ui.tab',
        href: '/admin-settings?group=sales',
        icon: null,
    },
    {
        titleKey: 'admin.tabs.authentication',
        href: '/admin-settings?group=authentication',
        icon: null,
    },
    {
        titleKey: 'admin.tabs.accounting',
        href: '/admin-settings?group=accounting',
        icon: null,
    },
    {
        titleKey: 'admin.tabs.security_logs',
        href: '/admin-settings?group=security-logs',
        icon: null,
    },
    {
        titleKey: 'admin.tabs.system_health',
        href: '/admin-settings?group=system_health',
        icon: null,
    },
    {
        titleKey: 'admin.tabs.backup',
        href: '/admin-settings?group=backup',
        icon: null,
    },
    {
        titleKey: 'admin.tabs.assistant',
        href: '/admin-settings?group=assistant',
        icon: null,
    },
];

export default function AdminSettingsLayout({
    children,
    currentGroup = 'general',
}: Readonly<AdminSettingsLayoutProps>) {
    const { t } = useTranslation();

    return (
        <SettingsShell
            title={t('admin.title')}
            description={t('admin.description')}
            items={sidebarNavItems.map((item) => ({
                title: t(item.titleKey),
                href: item.href,
                icon: item.icon,
                active:
                    (currentGroup === 'general' && !item.href.includes('?')) ||
                    item.href.includes(`group=${currentGroup}`),
            }))}
        >
            {children}
        </SettingsShell>
    );
}
