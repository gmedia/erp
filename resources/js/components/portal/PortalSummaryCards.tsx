'use client';

import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useTranslation } from '@/contexts/i18n-context';
import type { PortalSummary } from '@/types/portal';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import type { LucideIcon } from 'lucide-react';
import {
    AlertTriangle,
    FileText,
    ReceiptText,
    ShoppingCart,
    Wallet,
} from 'lucide-react';

function SummaryCard({
    label,
    value,
    meta,
    icon: Icon,
    testId,
    tone,
}: Readonly<{
    label: string;
    value: string;
    meta?: string;
    icon: LucideIcon;
    testId: string;
    tone?: 'warning' | 'destructive';
}>) {
    return (
        <Card data-testid={testId}>
            <CardHeader className="flex flex-row items-start justify-between gap-2 pb-2">
                <CardTitle className="text-sm font-medium text-muted-foreground">
                    {label}
                </CardTitle>
                <Icon className="size-4 shrink-0 text-muted-foreground" />
            </CardHeader>
            <CardContent>
                <p
                    className={
                        tone === 'destructive'
                            ? 'text-2xl font-semibold text-destructive-foreground tabular-nums'
                            : tone === 'warning'
                              ? 'text-2xl font-semibold text-warning tabular-nums'
                              : 'text-2xl font-semibold tabular-nums'
                    }
                >
                    {value}
                </p>
                {meta ? (
                    <p className="mt-1 text-xs text-muted-foreground">{meta}</p>
                ) : null}
            </CardContent>
        </Card>
    );
}

/** Baris KPI ringkasan akun pelanggan portal. */
export function PortalSummaryCards({
    summary,
}: Readonly<{ summary: PortalSummary }>) {
    const { t } = useTranslation();
    const money = (value: string): string =>
        formatCurrencyByRegionalSettings(value, { currency: 'IDR' });

    return (
        <div
            className="grid grid-cols-2 gap-3 lg:grid-cols-5"
            data-testid="portal-summary"
        >
            <SummaryCard
                label={t('portal_ui.dashboard.open_invoices')}
                value={String(summary.open_invoices_count)}
                icon={FileText}
                testId="portal-summary-open-invoices"
            />
            <SummaryCard
                label={t('portal_ui.dashboard.total_outstanding')}
                value={money(summary.total_outstanding_amount)}
                icon={Wallet}
                testId="portal-summary-outstanding"
            />
            <SummaryCard
                label={t('portal_ui.dashboard.overdue')}
                value={money(summary.overdue_amount)}
                icon={AlertTriangle}
                tone={
                    Number(summary.overdue_amount) > 0
                        ? 'destructive'
                        : undefined
                }
                testId="portal-summary-overdue"
            />
            <SummaryCard
                label={t('portal_ui.dashboard.active_orders')}
                value={String(summary.active_sales_orders_count)}
                icon={ShoppingCart}
                testId="portal-summary-orders"
            />
            <SummaryCard
                label={t('portal_ui.dashboard.recent_receipts')}
                value={String(summary.recent_receipts_count)}
                meta={t('portal_ui.dashboard.in_last_90_days')}
                icon={ReceiptText}
                testId="portal-summary-receipts"
            />
        </div>
    );
}
