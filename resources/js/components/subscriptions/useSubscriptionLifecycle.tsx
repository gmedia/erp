'use client';

import type { StatusActionConfig } from '@/components/common/StatusActionDialog';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityStatusAction } from '@/hooks/useEntityStatusAction';
import type { CustomerSubscription } from '@/types/subscription';
import { translateOr } from '@/utils/i18nFallback';
import { useCallback, useState } from 'react';
import type { SubscriptionLifecycleAction } from './SubscriptionColumns';
import {
    SUBSCRIPTION_API,
    SUBSCRIPTION_QUERY_NAME,
} from './subscription-helpers';

type LifecycleTarget = {
    action: SubscriptionLifecycleAction;
    item: CustomerSubscription;
};

/**
 * Aksi siklus hidup langganan (activate/pause/resume/cancel). Satu instance per
 * daftar: menyimpan target konfirmasi dan memanggil `POST /subscriptions/{ulid}/{aksi}`.
 */
export function useSubscriptionLifecycle() {
    const { t } = useTranslation();
    const [target, setTarget] = useState<LifecycleTarget | null>(null);

    const tr = (key: string, fallback: string) =>
        translateOr(t, `page.subscriptions.${key}`, fallback);

    const { run, processing } = useEntityStatusAction<
        CustomerSubscription,
        SubscriptionLifecycleAction
    >({
        endpoint: SUBSCRIPTION_API,
        queryKey: SUBSCRIPTION_QUERY_NAME,
        routeKey: 'ulid',
        successMessages: {
            activate: tr('success.activate', 'Subscription activated.'),
            pause: tr('success.pause', 'Subscription paused.'),
            resume: tr('success.resume', 'Subscription resumed.'),
            cancel: tr('success.cancel', 'Subscription cancelled.'),
        },
        failedMessage: tr(
            'action_failed',
            'Failed to update the subscription.',
        ),
    });

    const request = useCallback(
        (action: SubscriptionLifecycleAction, item: CustomerSubscription) =>
            setTarget({ action, item }),
        [],
    );

    const clear = useCallback(() => setTarget(null), []);

    const confirm = useCallback(async () => {
        if (!target) return;
        if (await run(target.item, target.action)) {
            setTarget(null);
        }
    }, [run, target]);

    const config: StatusActionConfig<SubscriptionLifecycleAction> | undefined =
        target
            ? {
                  action: target.action,
                  label: tr(`action.${target.action}`, target.action),
                  title: tr(`confirm.${target.action}_title`, target.action),
                  description: tr(
                      `confirm.${target.action}_description`,
                      target.action,
                  ),
                  confirmLabel: tr(`action.${target.action}`, target.action),
              }
            : undefined;

    return { config, processing, request, clear, confirm };
}
