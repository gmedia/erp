'use client';

import { Progress } from '@/components/ui/progress';
import { useTranslation } from '@/contexts/i18n-context';
import { type PettyCashFund } from '@/types/treasury';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';

export function imprestUsagePercent(fund: PettyCashFund): number {
    const limit = Number(fund.imprest_limit);
    if (!Number.isFinite(limit) || limit <= 0) {
        return 0;
    }

    const ratio = (Number(fund.current_balance) / limit) * 100;

    return Math.min(100, Math.max(0, Math.round(ratio)));
}

export function PettyCashImprestIndicator({
    fund,
}: Readonly<{ fund: PettyCashFund }>) {
    const { t } = useTranslation();
    const percent = imprestUsagePercent(fund);

    return (
        <div className="min-w-[10rem] space-y-1">
            <Progress
                value={percent}
                aria-label={t('page.petty_cash.imprest_usage', {
                    percent: String(percent),
                })}
            />
            <div className="flex items-center justify-between gap-2 text-xs text-muted-foreground">
                <span>
                    {t('page.petty_cash.balance')}{' '}
                    {formatCurrencyByRegionalSettings(fund.current_balance)}
                </span>
                <span>
                    {percent < 100
                        ? t('page.petty_cash.imprest_usage', {
                              percent: String(percent),
                          })
                        : t('page.petty_cash.replenish_not_needed')}
                </span>
            </div>
        </div>
    );
}
