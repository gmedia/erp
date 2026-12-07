'use client';

import { Card, CardContent } from '@/components/ui/card';
import { Skeleton } from '@/components/ui/skeleton';
import { useTranslation } from '@/contexts/i18n-context';
import { formatNumber } from '@/utils/formatters';
import { useEssLeaveBalances } from './useEssLeaveBalances';

/** Kartu saldo cuti per jenis (sisa besar, kuota/terpakai/tertunda kecil). */
export function EssLeaveBalanceCards() {
    const { t } = useTranslation();
    const { data, isLoading } = useEssLeaveBalances();

    if (isLoading) {
        return (
            <div className="grid grid-cols-2 gap-2 md:grid-cols-4">
                <Skeleton className="h-24 bg-muted" />
                <Skeleton className="h-24 bg-muted" />
            </div>
        );
    }

    if (!data || data.length === 0) {
        return (
            <p
                className="rounded-md border border-dashed p-3 text-sm text-muted-foreground"
                data-testid="ess-leave-balance-empty"
            >
                {t('page.hr_ess.balance_empty')}
            </p>
        );
    }

    return (
        <div
            className="grid grid-cols-2 gap-2 md:grid-cols-4"
            data-testid="ess-leave-balances"
        >
            {data.map((balance) => (
                <Card
                    key={balance.ulid}
                    className="gap-1 py-3"
                    data-testid="ess-leave-balance-card"
                >
                    <CardContent className="grid gap-0.5 px-3">
                        <p className="truncate text-xs text-muted-foreground">
                            {balance.leave_type?.name ?? '-'}
                        </p>
                        <p className="text-2xl font-semibold tabular-nums">
                            {formatNumber(balance.available_days)}
                            <span className="ml-1 text-xs font-normal text-muted-foreground">
                                {t('page.hr_ess.days_unit')}
                            </span>
                        </p>
                        <p className="text-xs text-muted-foreground">
                            {t('page.hr_ess.balance_breakdown', {
                                // Kuota total = jatah tahun ini + sisa tahun lalu yang dibawa.
                                quota: formatNumber(
                                    Number(balance.entitled_days) +
                                        Number(balance.carried_over_days),
                                ),
                                used: formatNumber(balance.used_days),
                                pending: formatNumber(balance.pending_days),
                            })}
                        </p>
                    </CardContent>
                </Card>
            ))}
        </div>
    );
}
