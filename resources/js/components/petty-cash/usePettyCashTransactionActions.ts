'use client';

import { useQueryClient } from '@tanstack/react-query';

import { type StatusActionConfig } from '@/components/common/StatusActionDialog';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityStatusAction } from '@/hooks/useEntityStatusAction';
import { type PettyCashTransaction } from '@/types/treasury';

export type PettyCashTransactionAction = 'post' | 'cancel';

const ENDPOINT = '/api/petty-cash-transactions';
const QUERY_KEY = 'petty-cash-transactions';

export function usePettyCashTransactionActions() {
    const { t } = useTranslation();
    const queryClient = useQueryClient();

    const { run, processing } = useEntityStatusAction<
        PettyCashTransaction,
        PettyCashTransactionAction
    >({
        endpoint: ENDPOINT,
        queryKey: QUERY_KEY,
        routeKey: 'ulid',
        onSuccess: () => {
            void queryClient.invalidateQueries({
                queryKey: ['petty-cash-funds'],
            });
            void queryClient.invalidateQueries({
                queryKey: ['petty-cash-replenishment'],
            });
        },
        successMessages: {
            post: t('page.petty_cash.posted'),
            cancel: t('page.petty_cash.cancelled'),
        },
        failedMessage: t('page.petty_cash.post_failed'),
        failedMessages: { cancel: t('page.petty_cash.cancel_failed') },
    });

    const configFor = (
        item: PettyCashTransaction,
    ): StatusActionConfig<PettyCashTransactionAction>[] => {
        const number = item.transaction_number ?? '';

        if (item.status === 'draft') {
            return [
                {
                    action: 'post',
                    label: t('page.petty_cash.post'),
                    title: t('page.petty_cash.post_title'),
                    description: t('page.petty_cash.post_description', {
                        number,
                    }),
                    confirmLabel: t('page.petty_cash.post_confirm'),
                },
            ];
        }

        if (item.status === 'posted') {
            return [
                {
                    action: 'cancel',
                    label: t('page.petty_cash.cancel_transaction'),
                    title: t('page.petty_cash.cancel_title'),
                    description: t('page.petty_cash.cancel_description', {
                        number,
                    }),
                    confirmLabel: t('page.petty_cash.cancel_confirm'),
                },
            ];
        }

        return [];
    };

    return {
        run,
        processing,
        processingLabel: (action: PettyCashTransactionAction) =>
            action === 'post'
                ? t('page.petty_cash.posting')
                : t('page.petty_cash.cancelling'),
        configFor,
    };
}
