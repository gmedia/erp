'use client';

import type { StatusActionConfig } from '@/components/common/StatusActionDialog';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityStatusAction } from '@/hooks/useEntityStatusAction';
import type { SubscriptionBillingRecord } from '@/types/subscription';
import { useCallback, useState } from 'react';
import {
    SUBSCRIPTION_BILLING_RECORD_API,
    SUBSCRIPTION_BILLING_RECORD_QUERY_NAME,
} from './subscription-helpers';

/**
 * Coba ulang catatan penagihan gagal: `POST /subscription-billing-records/{ulid}/retry` setelah konfirmasi.
 * Menyegarkan daftar catatan dan ringkasan MRR setelah berhasil.
 */
export function useBillingRecordRetry(onDone: () => void) {
    const { t } = useTranslation();
    const [target, setTarget] = useState<SubscriptionBillingRecord | null>(
        null,
    );

    const { run, processing } = useEntityStatusAction<
        SubscriptionBillingRecord,
        'retry'
    >({
        endpoint: SUBSCRIPTION_BILLING_RECORD_API,
        queryKey: SUBSCRIPTION_BILLING_RECORD_QUERY_NAME,
        routeKey: 'ulid',
        successMessages: {
            retry: t('page.subscriptions.runs.retry.success'),
        },
        failedMessage: t('page.subscriptions.runs.retry.failed'),
    });

    const request = useCallback(
        (record: SubscriptionBillingRecord) => setTarget(record),
        [],
    );
    const clear = useCallback(() => setTarget(null), []);

    const confirm = useCallback(async () => {
        if (!target) return;
        if (await run(target, 'retry')) {
            setTarget(null);
            onDone();
        }
    }, [run, target, onDone]);

    const config: StatusActionConfig<'retry'> | undefined = target
        ? {
              action: 'retry',
              label: t('page.subscriptions.runs.retry.action'),
              title: t('page.subscriptions.runs.retry.title'),
              description: t('page.subscriptions.runs.retry.description'),
              confirmLabel: t('page.subscriptions.runs.retry.action'),
          }
        : undefined;

    return { config, processing, request, clear, confirm };
}
