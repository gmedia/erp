import DashboardPageShell from '@/components/common/DashboardPageShell';
import { KpiCard } from '@/components/common/KpiCard';
import {
    HomeDashboardWidgets,
    type HomeWidgets,
} from '@/components/home-dashboard/home-dashboard-widgets';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import axios from '@/lib/axios';
import { type BreadcrumbItem } from '@/types';
import { formatNumberByRegionalSettings } from '@/utils/number-format';
import { useQuery } from '@tanstack/react-query';
import type { LucideIcon } from 'lucide-react';
import {
    Activity,
    BookOpen,
    Boxes,
    Building2,
    ChartNoAxesCombined,
    ClipboardCheck,
    FileText,
    LayoutGrid,
    Package,
    PackageSearch,
    Receipt,
    ShieldCheck,
    ShoppingCart,
    TrendingUp,
    Users,
    Warehouse,
} from 'lucide-react';
import { Link } from 'react-router-dom';

type Totals = {
    customers: number;
    employees: number;
    suppliers: number;
    assets: number;
};

type DashboardShortcut = {
    key: string;
    label: string;
    href: string;
    icon?: string;
};

type DashboardPayload = {
    totals: Totals;
    widgets?: HomeWidgets;
    shortcuts?: DashboardShortcut[];
};

type DashboardApiResponse = {
    data: DashboardPayload;
};

async function fetchDashboard(): Promise<DashboardPayload> {
    const res = await axios.get<DashboardApiResponse>('/api/dashboard');
    return res.data.data;
}

const SHORTCUT_ICONS: Record<string, LucideIcon> = {
    'clipboard-check': ClipboardCheck,
    'shopping-cart': ShoppingCart,
    'package-search': PackageSearch,
    'file-text': FileText,
    receipt: Receipt,
    'trending-up': TrendingUp,
    'book-open': BookOpen,
    'chart-no-axes-combined': ChartNoAxesCombined,
    'shield-check': ShieldCheck,
    activity: Activity,
    package: Package,
    'building-2': Building2,
    users: Users,
    warehouse: Warehouse,
    boxes: Boxes,
};

const SHORTCUT_PERMISSIONS: Record<string, string | null> = {
    'my-approvals': null,
    'purchase-orders': 'purchase_order',
    'stock-monitor': 'stock_monitor',
    'customer-invoices': 'customer_invoice',
    'supplier-bills': 'supplier_bill',
    'sales-orders': 'sales_order',
    'journal-entries': 'journal_entry',
    'financial-dashboard': 'financial_dashboard',
    'approval-monitoring': 'approval_monitoring',
    'business-health-check': 'business_health_check.view',
    products: 'product',
    employees: 'employee',
    customers: 'customer',
    suppliers: 'supplier',
    assets: 'asset',
};

export default function Dashboard() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const tx = (key: string, fallback: string): string => {
        const translated = t(key);
        return translated === key ? fallback : translated;
    };
    const breadcrumbs: BreadcrumbItem[] = [
        {
            title: tx('menu.dashboard', 'Dashboard'),
            href: '/dashboard',
        },
    ];
    const { data, isLoading, isError, error, refetch } = useQuery({
        queryKey: ['home-dashboard'],
        queryFn: fetchDashboard,
        staleTime: 60_000,
    });

    const totals: Totals = data?.totals ?? {
        customers: 0,
        employees: 0,
        suppliers: 0,
        assets: 0,
    };

    const cards = [
        {
            permission: 'customer',
            testId: 'dashboard-master-customers',
            title: tx('dashboard.total_customers', 'Total Customers'),
            icon: Users,
            iconColor: 'text-info',
            value: totals.customers,
        },
        {
            permission: 'employee',
            testId: 'dashboard-master-employees',
            title: tx('dashboard.total_employees', 'Total Employees'),
            icon: Building2,
            iconColor: 'text-success',
            value: totals.employees,
        },
        {
            permission: 'supplier',
            testId: 'dashboard-master-suppliers',
            title: tx('dashboard.total_suppliers', 'Total Suppliers'),
            icon: Warehouse,
            iconColor: 'text-warning',
            value: totals.suppliers,
        },
        {
            permission: 'asset',
            testId: 'dashboard-master-assets',
            title: tx('dashboard.total_assets', 'Total Assets'),
            icon: Boxes,
            iconColor: 'text-chart-3',
            value: totals.assets,
        },
    ] as const;

    const visibleCards = cards.filter((card) => can(card.permission));
    const hasAllMasterPermissions =
        can('customer') && can('employee') && can('supplier') && can('asset');

    const shortcutLabels: Record<
        string,
        { title: string; description: string }
    > = {
        'my-approvals': {
            title: tx('menu.my_approvals', 'My Approvals'),
            description: tx(
                'dashboard.shortcut_my_approvals_description',
                'Review pending requests',
            ),
        },
        'purchase-orders': {
            title: tx('menu.purchase_order', 'Purchase Orders'),
            description: tx(
                'dashboard.shortcut_purchase_orders_description',
                'Open the PO list',
            ),
        },
        'stock-monitor': {
            title: tx('menu.stock_monitor', 'Stock Monitor'),
            description: tx(
                'dashboard.shortcut_stock_monitor_description',
                'On-hand quantity by warehouse',
            ),
        },
    };

    const fallbackShortcuts: DashboardShortcut[] = [
        {
            key: 'my-approvals',
            label: tx('menu.my_approvals', 'My Approvals'),
            href: '/my-approvals',
            icon: 'clipboard-check',
        },
    ];

    const shortcuts = (data?.shortcuts ?? fallbackShortcuts)
        .filter((item) => {
            const required = SHORTCUT_PERMISSIONS[item.key] ?? null;
            return required === null || can(required);
        })
        .map((item) => {
            const known = shortcutLabels[item.key];
            const suffix = item.key.replaceAll('-', '_');
            return {
                key: item.key,
                href: item.href,
                title:
                    known?.title ??
                    tx(`dashboard.home.shortcut_${suffix}`, item.label),
                description:
                    known?.description ??
                    tx(
                        `dashboard.home.shortcut_${suffix}_description`,
                        item.label,
                    ),
                icon:
                    (item.icon ? SHORTCUT_ICONS[item.icon] : undefined) ??
                    LayoutGrid,
            };
        });

    const composition = [
        {
            key: 'customers',
            label: tx('dashboard.customers', 'Customers'),
            value: totals.customers,
            barClass: 'bg-info',
        },
        {
            key: 'employees',
            label: tx('dashboard.employees', 'Employees'),
            value: totals.employees,
            barClass: 'bg-success',
        },
        {
            key: 'suppliers',
            label: tx('dashboard.suppliers', 'Suppliers'),
            value: totals.suppliers,
            barClass: 'bg-warning',
        },
        {
            key: 'assets',
            label: tx('dashboard.assets', 'Assets'),
            value: totals.assets,
            barClass: 'bg-chart-3',
        },
    ] as const;

    const maxComposition = Math.max(...composition.map((row) => row.value), 1);

    return (
        <DashboardPageShell
            title={tx('menu.dashboard', 'Dashboard')}
            heading="Dashboard"
            headingKey="menu.dashboard"
            description="At-a-glance entity counts, operational shortcuts, and master-data mix. Financial KPIs stay on Financial Dashboard."
            descriptionKey="page.dashboard.description"
            breadcrumbs={breadcrumbs}
            isLoading={isLoading}
            isError={isError}
            error={error instanceof Error ? error : null}
            errorMessage="Failed to fetch dashboard totals. Please try refreshing."
            refetch={() => {
                void refetch();
            }}
        >
            {(isLoading || visibleCards.length > 0) && (
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    {isLoading
                        ? (['c1', 'c2', 'c3', 'c4'] as const).map((key) => (
                              <div
                                  key={key}
                                  className="animate-pulse rounded-xl bg-card p-6"
                              >
                                  <div className="mb-2 h-4 w-28 rounded bg-muted" />
                                  <div className="h-8 w-20 rounded bg-muted" />
                              </div>
                          ))
                        : visibleCards.map((card) => (
                              <KpiCard
                                  key={card.title}
                                  testId={card.testId}
                                  title={card.title}
                                  icon={card.icon}
                                  formattedValue={formatNumberByRegionalSettings(
                                      card.value,
                                  )}
                                  iconColor={card.iconColor}
                              />
                          ))}
                </div>
            )}

            <HomeDashboardWidgets widgets={data?.widgets} />

            <div
                className={`grid grid-cols-1 gap-4 ${
                    hasAllMasterPermissions
                        ? 'lg:grid-cols-2'
                        : 'lg:grid-cols-1'
                }`}
            >
                <Card data-testid="dashboard-shortcuts">
                    <CardHeader>
                        <CardTitle>
                            {tx('dashboard.shortcuts', 'Shortcuts')}
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="grid gap-2">
                        {shortcuts.map((item) => (
                            <Link
                                key={item.key}
                                to={item.href}
                                className="flex items-start gap-3 rounded-lg border p-3 text-left transition-colors hover:bg-accent max-md:min-h-11"
                            >
                                <item.icon className="mt-0.5 size-4 shrink-0 text-muted-foreground" />
                                <span className="min-w-0">
                                    <span className="block text-sm font-medium">
                                        {item.title}
                                    </span>
                                    <span className="block text-xs text-muted-foreground">
                                        {item.description}
                                    </span>
                                </span>
                            </Link>
                        ))}
                    </CardContent>
                </Card>

                {hasAllMasterPermissions && (
                    <Card data-testid="dashboard-mix">
                        <CardHeader>
                            <CardTitle>
                                {tx(
                                    'dashboard.master_data_mix',
                                    'Master data mix',
                                )}
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-3">
                            {composition.map((row) => (
                                <div key={row.key} className="space-y-1">
                                    <div className="flex items-center justify-between text-sm">
                                        <span>{row.label}</span>
                                        <span className="text-muted-foreground tabular-nums">
                                            {formatNumberByRegionalSettings(
                                                row.value,
                                            )}
                                        </span>
                                    </div>
                                    <div className="h-2 overflow-hidden rounded-full bg-muted">
                                        <div
                                            className={`h-full rounded-full ${row.barClass}`}
                                            style={{
                                                width: `${(row.value / maxComposition) * 100}%`,
                                            }}
                                        />
                                    </div>
                                </div>
                            ))}
                            <p className="text-xs text-muted-foreground">
                                {tx(
                                    'dashboard.mix_footer',
                                    'Operational counts only. Financial KPIs stay on Financial Dashboard.',
                                )}
                            </p>
                        </CardContent>
                    </Card>
                )}
            </div>
        </DashboardPageShell>
    );
}
