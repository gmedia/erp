import { KpiCard } from '@/components/common/KpiCard';
import { Skeleton } from '@/components/ui/skeleton';
import { useTranslation } from '@/contexts/i18n-context';
import { extractPortalErrorMessage } from '@/lib/portal-vendor';
import type { PortalVendorSummary } from '@/types/portal';
import { formatCurrency } from '@/utils/formatters';
import { Banknote, FileText, ShoppingCart, Wallet } from 'lucide-react';

interface PortalSummaryCardsProps {
    summary: PortalVendorSummary | undefined;
    isLoading: boolean;
    error?: unknown;
}

export function PortalSummaryCards({
    summary,
    isLoading,
    error,
}: Readonly<PortalSummaryCardsProps>) {
    const { t } = useTranslation();

    if (isLoading) {
        return (
            <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                {Array.from({ length: 4 }).map((_, index) => (
                    <Skeleton
                        key={index}
                        className="h-[104px] w-full rounded-xl bg-muted"
                    />
                ))}
            </div>
        );
    }

    if (!summary) {
        return (
            <p className="text-sm text-destructive-foreground">
                {extractPortalErrorMessage(error)}
            </p>
        );
    }

    return (
        <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <KpiCard
                title={t('portal_vendor.summary_open_pos')}
                icon={ShoppingCart}
                formattedValue={String(summary.open_purchase_orders_count)}
                iconColor="text-muted-foreground"
            />
            <KpiCard
                title={t('portal_vendor.summary_submitted_bills')}
                icon={FileText}
                formattedValue={String(summary.submitted_bills_count)}
                iconColor="text-muted-foreground"
            />
            <KpiCard
                title={t('portal_vendor.summary_pending_payment')}
                icon={Wallet}
                formattedValue={formatCurrency(summary.pending_payment_amount)}
                iconColor="text-muted-foreground"
            />
            <KpiCard
                title={t('portal_vendor.summary_paid_ytd')}
                icon={Banknote}
                formattedValue={formatCurrency(summary.paid_amount_ytd)}
                iconColor="text-muted-foreground"
            />
        </div>
    );
}
