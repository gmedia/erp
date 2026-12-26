import { KpiCard } from '@/components/common/KpiCard';
import { useTranslation } from '@/contexts/i18n-context';
import { formatCurrency } from '@/utils/formatters';
import { formatNumberByRegionalSettings } from '@/utils/number-format';
import type { LucideIcon } from 'lucide-react';
import {
    BookOpen,
    ClipboardCheck,
    FileText,
    PackageSearch,
    Receipt,
    ShoppingCart,
    TrendingUp,
} from 'lucide-react';
import { Link } from 'react-router-dom';

export type HomeWidgets = {
    pending_approvals?: { count: number; href: string };
    ar_overview?: {
        open_invoices: number;
        amount_due: string;
        href: string;
    };
    ap_overview?: {
        open_bills: number;
        amount_due: string;
        href: string;
    };
    finance_overview?: {
        posted_count: number;
        draft_count: number;
        period?: string;
        href: string;
    };
    sales_overview?: {
        month_orders: number;
        confirmed_orders: number;
        href: string;
    };
    purchasing_overview?: { open_orders: number; href: string };
    inventory_overview?: { active_products: number; href: string };
};

type WidgetViewItem = {
    key: string;
    title: string;
    value: string;
    meta: string;
    icon: LucideIcon;
    iconColor: string;
    href: string;
    testId: string;
};

type HomeDashboardWidgetsProps = {
    widgets?: HomeWidgets;
};

export function HomeDashboardWidgets({
    widgets,
}: Readonly<HomeDashboardWidgetsProps>) {
    const { t } = useTranslation();
    const tx = (key: string, fallback: string): string => {
        const translated = t(key);
        return translated === key ? fallback : translated;
    };

    if (!widgets) {
        return null;
    }

    const items: WidgetViewItem[] = [];
    const linkLabel = tx('dashboard.home.view_details', 'View details');

    if (widgets.pending_approvals) {
        items.push({
            key: 'pending_approvals',
            title: tx(
                'dashboard.home.pending_approvals_title',
                'Pending Approvals',
            ),
            value: formatNumberByRegionalSettings(
                widgets.pending_approvals.count,
            ),
            meta: tx(
                'dashboard.home.pending_approvals_meta',
                'Requests waiting for your review',
            ),
            icon: ClipboardCheck,
            iconColor: 'text-info',
            href: widgets.pending_approvals.href,
            testId: 'dashboard-widget-pending-approvals',
        });
    }

    if (widgets.ar_overview) {
        items.push({
            key: 'ar_overview',
            title: tx('dashboard.home.ar_title', 'Receivables Overview'),
            value: formatCurrency(widgets.ar_overview.amount_due),
            meta: t('dashboard.home.ar_meta', {
                count: formatNumberByRegionalSettings(
                    widgets.ar_overview.open_invoices,
                ),
            }),
            icon: FileText,
            iconColor: 'text-success',
            href: widgets.ar_overview.href,
            testId: 'dashboard-widget-ar-overview',
        });
    }

    if (widgets.ap_overview) {
        items.push({
            key: 'ap_overview',
            title: tx('dashboard.home.ap_title', 'Payables Overview'),
            value: formatCurrency(widgets.ap_overview.amount_due),
            meta: t('dashboard.home.ap_meta', {
                count: formatNumberByRegionalSettings(
                    widgets.ap_overview.open_bills,
                ),
            }),
            icon: Receipt,
            iconColor: 'text-warning',
            href: widgets.ap_overview.href,
            testId: 'dashboard-widget-ap-overview',
        });
    }

    if (widgets.finance_overview) {
        items.push({
            key: 'finance_overview',
            title: tx(
                'dashboard.home.finance_title',
                'Posted Journals (This Month)',
            ),
            value: formatNumberByRegionalSettings(
                widgets.finance_overview.posted_count,
            ),
            meta: t('dashboard.home.finance_drafts_meta', {
                count: formatNumberByRegionalSettings(
                    widgets.finance_overview.draft_count,
                ),
            }),
            icon: BookOpen,
            iconColor: 'text-chart-3',
            href: widgets.finance_overview.href,
            testId: 'dashboard-widget-finance-overview',
        });
    }

    if (widgets.sales_overview) {
        items.push({
            key: 'sales_overview',
            title: tx('dashboard.home.sales_title', 'Sales This Month'),
            value: formatNumberByRegionalSettings(
                widgets.sales_overview.month_orders,
            ),
            meta: t('dashboard.home.sales_meta', {
                count: formatNumberByRegionalSettings(
                    widgets.sales_overview.confirmed_orders,
                ),
            }),
            icon: TrendingUp,
            iconColor: 'text-info',
            href: widgets.sales_overview.href,
            testId: 'dashboard-widget-sales-overview',
        });
    }

    if (widgets.purchasing_overview) {
        items.push({
            key: 'purchasing_overview',
            title: tx('dashboard.home.purchasing_title', 'Purchasing Overview'),
            value: formatNumberByRegionalSettings(
                widgets.purchasing_overview.open_orders,
            ),
            meta: tx(
                'dashboard.home.purchasing_meta',
                'Open purchase orders to follow up',
            ),
            icon: ShoppingCart,
            iconColor: 'text-warning',
            href: widgets.purchasing_overview.href,
            testId: 'dashboard-widget-purchasing-overview',
        });
    }

    if (widgets.inventory_overview) {
        items.push({
            key: 'inventory_overview',
            title: tx('dashboard.home.inventory_title', 'Active Products'),
            value: formatNumberByRegionalSettings(
                widgets.inventory_overview.active_products,
            ),
            meta: tx(
                'dashboard.home.inventory_meta',
                'Active products in catalog',
            ),
            icon: PackageSearch,
            iconColor: 'text-info',
            href: widgets.inventory_overview.href,
            testId: 'dashboard-widget-inventory-overview',
        });
    }

    if (items.length === 0) {
        return null;
    }

    return (
        <section
            aria-label={tx(
                'dashboard.home.widgets_title',
                'Your Operational Overview',
            )}
            className="space-y-3"
            data-testid="dashboard-home-widgets"
        >
            <div className="space-y-1">
                <h2 className="text-base font-semibold">
                    {tx(
                        'dashboard.home.widgets_title',
                        'Your Operational Overview',
                    )}
                </h2>
                <p className="text-sm text-muted-foreground">
                    {tx(
                        'dashboard.home.widgets_subtitle',
                        'Live summaries tailored to the modules you can access.',
                    )}
                </p>
            </div>
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                {items.map((item) => (
                    <KpiCard
                        key={item.key}
                        testId={item.testId}
                        title={item.title}
                        icon={item.icon}
                        iconColor={item.iconColor}
                        formattedValue={item.value}
                    >
                        <p className="mt-1 text-xs text-muted-foreground">
                            {item.meta}
                        </p>
                        <Link
                            to={item.href}
                            className="mt-2 inline-flex items-center text-xs font-medium text-info hover:underline max-md:min-h-11"
                        >
                            {linkLabel}
                        </Link>
                    </KpiCard>
                ))}
            </div>
        </section>
    );
}
