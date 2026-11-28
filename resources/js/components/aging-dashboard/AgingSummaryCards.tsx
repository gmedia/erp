import { KpiCard } from '@/components/common/KpiCard';
import { Badge } from '@/components/ui/badge';
import { Skeleton } from '@/components/ui/skeleton';
import { useTranslation } from '@/contexts/i18n-context';
import { formatCurrency } from '@/lib/utils';
import { formatPercent } from '@/utils/formatters';
import { Clock, CreditCard, Wallet } from 'lucide-react';
import { memo } from 'react';
import type { AgingSummary } from '../../hooks/useAgingDashboard';

interface AgingSummaryCardsProps {
    readonly arSummary?: AgingSummary;
    readonly apSummary?: AgingSummary;
    readonly isLoading?: boolean;
}

export const AgingSummaryCards = memo<AgingSummaryCardsProps>(
    function AgingSummaryCards({ arSummary, apSummary, isLoading }) {
        const { t } = useTranslation();

        if (isLoading || !arSummary || !apSummary) {
            return (
                <div className="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-4">
                    {['card-1', 'card-2', 'card-3', 'card-4'].map((key) => (
                        <Skeleton key={key} className="h-32 w-full" />
                    ))}
                </div>
            );
        }

        const getOverdueBadgeVariant = (
            percentage: number,
        ): 'success' | 'warning' | 'destructive-soft' => {
            if (percentage === 0) return 'success';
            if (percentage < 10) return 'warning';
            return 'destructive-soft';
        };

        const cards = [
            {
                title: t('agingDashboard.total_receivables'),
                icon: Wallet,
                iconColor: 'text-success',
                value: arSummary.total_outstanding,
                formattedValue: formatCurrency(arSummary.total_outstanding),
                footer: (
                    <div className="mt-2 flex items-center gap-2">
                        <span className="text-xs text-muted-foreground">
                            {t('agingDashboard.open_invoices', {
                                count: String(arSummary.invoice_count),
                            })}
                        </span>
                    </div>
                ),
            },
            {
                title: t('agingDashboard.ar_overdue'),
                icon: Clock,
                iconColor: 'text-warning',
                value: arSummary.overdue_amount,
                formattedValue: formatCurrency(arSummary.overdue_amount),
                footer: (
                    <div className="mt-2 flex items-center gap-2">
                        <Badge
                            variant={getOverdueBadgeVariant(
                                arSummary.overdue_percentage,
                            )}
                            className="text-xs font-medium"
                        >
                            {formatPercent(arSummary.overdue_percentage, {
                                minimumFractionDigits: 1,
                                maximumFractionDigits: 1,
                            })}
                        </Badge>
                        <span className="text-xs text-muted-foreground">
                            {t('agingDashboard.overdue_count', {
                                count: String(arSummary.overdue_count),
                            })}
                        </span>
                    </div>
                ),
            },
            {
                title: t('agingDashboard.total_payables'),
                icon: CreditCard,
                iconColor: 'text-destructive-foreground',
                value: apSummary.total_outstanding,
                formattedValue: formatCurrency(apSummary.total_outstanding),
                footer: (
                    <div className="mt-2 flex items-center gap-2">
                        <span className="text-xs text-muted-foreground">
                            {t('agingDashboard.open_bills', {
                                count: String(apSummary.invoice_count),
                            })}
                        </span>
                    </div>
                ),
            },
            {
                title: t('agingDashboard.ap_overdue'),
                icon: Clock,
                iconColor: 'text-warning',
                value: apSummary.overdue_amount,
                formattedValue: formatCurrency(apSummary.overdue_amount),
                footer: (
                    <div className="mt-2 flex items-center gap-2">
                        <Badge
                            variant={getOverdueBadgeVariant(
                                apSummary.overdue_percentage,
                            )}
                            className="text-xs font-medium"
                        >
                            {formatPercent(apSummary.overdue_percentage, {
                                minimumFractionDigits: 1,
                                maximumFractionDigits: 1,
                            })}
                        </Badge>
                        <span className="text-xs text-muted-foreground">
                            {t('agingDashboard.overdue_count', {
                                count: String(apSummary.overdue_count),
                            })}
                        </span>
                    </div>
                ),
            },
        ];

        return (
            <div className="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-4">
                {cards.map((card) => (
                    <KpiCard
                        key={card.title}
                        title={card.title}
                        icon={card.icon}
                        formattedValue={card.formattedValue}
                        iconColor={card.iconColor}
                    >
                        {card.footer}
                    </KpiCard>
                ))}
            </div>
        );
    },
);
