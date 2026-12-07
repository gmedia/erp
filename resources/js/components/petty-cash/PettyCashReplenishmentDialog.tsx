'use client';

import { memo } from 'react';

import { ViewField } from '@/components/common/ViewField';
import { ViewModalShell } from '@/components/common/ViewModalShell';
import { useTranslation } from '@/contexts/i18n-context';
import axiosInstance from '@/lib/axios';
import {
    type PettyCashFund,
    type PettyCashReplenishmentSummary,
} from '@/types/treasury';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';
import { useQuery } from '@tanstack/react-query';

interface PettyCashReplenishmentDialogProps {
    open: boolean;
    onClose: () => void;
    fund: PettyCashFund | null;
}

function PettyCashReplenishmentDialogContent({
    open,
    onClose,
    fund,
}: Readonly<PettyCashReplenishmentDialogProps>) {
    const { t } = useTranslation();
    const fundUlid = fund?.ulid ?? '';

    const summary = useQuery({
        queryKey: ['petty-cash-replenishment', fundUlid],
        enabled: open && fundUlid !== '',
        queryFn: async () => {
            const response = await axiosInstance.get<{
                data: PettyCashReplenishmentSummary;
            }>(`/api/petty-cash-funds/${fundUlid}/replenishment-summary`);

            return response.data.data;
        },
    });

    return (
        <ViewModalShell
            open={open}
            onClose={onClose}
            title={t('page.petty_cash.replenishment_summary')}
            description={fund?.name ?? ''}
        >
            <div className="grid gap-3 sm:grid-cols-2">
                <ViewField
                    label={t('page.petty_cash.imprest_limit')}
                    value={
                        summary.data
                            ? formatCurrencyByRegionalSettings(
                                  summary.data.imprest_limit,
                              )
                            : null
                    }
                />
                <ViewField
                    label={t('page.petty_cash.balance')}
                    value={
                        summary.data
                            ? formatCurrencyByRegionalSettings(
                                  summary.data.current_balance,
                              )
                            : null
                    }
                />
                <ViewField
                    label={t('page.petty_cash.replenish_amount')}
                    value={
                        summary.data
                            ? formatCurrencyByRegionalSettings(
                                  summary.data.replenish_amount,
                              )
                            : null
                    }
                />
                <ViewField
                    label={t('page.petty_cash.status')}
                    value={
                        summary.data?.needs_replenishment
                            ? t('page.petty_cash.replenish_needed', {
                                  amount: formatCurrencyByRegionalSettings(
                                      summary.data.replenish_amount,
                                  ),
                              })
                            : t('page.petty_cash.replenish_not_needed')
                    }
                />
            </div>
        </ViewModalShell>
    );
}

export const PettyCashReplenishmentDialog =
    memo<PettyCashReplenishmentDialogProps>(
        function PettyCashReplenishmentDialog(props) {
            return <PettyCashReplenishmentDialogContent {...props} />;
        },
    );
