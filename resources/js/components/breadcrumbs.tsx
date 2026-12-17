import {
    Breadcrumb,
    BreadcrumbEllipsis,
    BreadcrumbItem,
    BreadcrumbLink,
    BreadcrumbList,
    BreadcrumbPage,
    BreadcrumbSeparator,
} from '@/components/ui/breadcrumb';
import { useAuth } from '@/contexts/auth-context';
import { useTranslation, useTranslations } from '@/contexts/i18n-context';
import { resolveBreadcrumbs } from '@/lib/breadcrumb-trail';
import { cn } from '@/lib/utils';
import { type BreadcrumbItem as BreadcrumbItemType } from '@/types';
import { Fragment } from 'react';
import { Link, useLocation } from 'react-router-dom';

export function Breadcrumbs({
    breadcrumbs,
}: Readonly<{
    breadcrumbs?: BreadcrumbItemType[];
}>) {
    const { menus } = useAuth();
    const { t } = useTranslation();
    const translations = useTranslations();
    const { pathname } = useLocation();
    const items = resolveBreadcrumbs(
        menus ?? [],
        pathname,
        breadcrumbs?.map((item) => {
            if (!item.titleKey) {
                return item;
            }
            const translated = t(item.titleKey);
            return {
                ...item,
                title: translated === item.titleKey ? item.title : translated,
            };
        }),
        (name, displayName) => {
            // Sebagian nama menu sudah berupa kunci datar di namespace `menu`
            // (mis. `master.data`). Nama menu lain tetap memakai display_name.
            if (name.includes('.')) {
                const direct = translations.menu?.[name];
                if (typeof direct === 'string') {
                    return direct;
                }
            }

            const key = `menu.${name}`;
            const translated = t(key);
            return translated === key ? displayName : translated;
        },
    );

    if (items.length === 0) {
        return null;
    }

    const collapseLeadingOnMobile = items.length > 2;

    return (
        <Breadcrumb className="min-w-0 flex-1 overflow-hidden">
            <BreadcrumbList>
                {collapseLeadingOnMobile && (
                    <>
                        <BreadcrumbItem className="shrink-0 sm:hidden">
                            <BreadcrumbEllipsis className="size-4 shrink-0" />
                        </BreadcrumbItem>
                        <BreadcrumbSeparator className="shrink-0 sm:hidden" />
                    </>
                )}
                {items.map((item, index) => {
                    const isLast = index === items.length - 1;
                    const hideOnMobile =
                        collapseLeadingOnMobile && index < items.length - 2;
                    return (
                        <Fragment key={`${item.href}-${item.title}`}>
                            <BreadcrumbItem
                                className={cn(
                                    'min-w-0',
                                    hideOnMobile && 'hidden sm:inline-flex',
                                    !isLast && 'shrink-[2]',
                                )}
                            >
                                {isLast ? (
                                    <BreadcrumbPage>
                                        {item.title}
                                    </BreadcrumbPage>
                                ) : (
                                    <BreadcrumbLink asChild>
                                        <Link to={item.href}>{item.title}</Link>
                                    </BreadcrumbLink>
                                )}
                            </BreadcrumbItem>
                            {!isLast && (
                                <BreadcrumbSeparator
                                    className={cn(
                                        'shrink-0',
                                        hideOnMobile && 'hidden sm:block',
                                    )}
                                />
                            )}
                        </Fragment>
                    );
                })}
            </BreadcrumbList>
        </Breadcrumb>
    );
}
