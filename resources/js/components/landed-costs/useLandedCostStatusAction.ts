'use client';

import {
    LANDED_COST_API,
    LANDED_COST_QUERY,
} from '@/components/landed-costs/landed-cost-helpers';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityStatusAction } from '@/hooks/useEntityStatusAction';
import { type LandedCost } from '@/types/landed-cost';
import { translateOr } from '@/utils/i18nFallback';

type LandedCostStatusAction = 'post' | 'cancel';

export function useLandedCostStatusAction({
    onPosted,
}: {
    onPosted?: () => void;
}) {
    const { t } = useTranslation();
    const tr = (key: string, fallback: string) =>
        translateOr(t, `page.landed_costs.${key}`, fallback);

    return useEntityStatusAction<LandedCost, LandedCostStatusAction>({
        endpoint: LANDED_COST_API,
        queryKey: LANDED_COST_QUERY,
        routeKey: 'ulid',
        successMessages: {
            post: tr('posted_success', 'Landed cost posted.'),
            cancel: tr('cancelled_success', 'Landed cost posting cancelled.'),
        },
        failedMessage: tr('posted_failed', 'Failed to update landed cost.'),
        failedMessages: {
            post: tr('posted_failed', 'Failed to post landed cost.'),
            cancel: tr(
                'cancelled_failed',
                'Failed to cancel landed cost posting.',
            ),
        },
        onSuccess: () => onPosted?.(),
    });
}
