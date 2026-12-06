'use client';

import {
    LANDED_COST_API,
    LANDED_COST_QUERY,
} from '@/components/landed-costs/landed-cost-helpers';
import { useEntityStatusAction } from '@/hooks/useEntityStatusAction';
import { type LandedCost } from '@/types/landed-cost';

type LandedCostStatusAction = 'post' | 'cancel';

export function useLandedCostStatusAction({
    onPosted,
}: {
    onPosted?: () => void;
}) {
    return useEntityStatusAction<LandedCost, LandedCostStatusAction>({
        endpoint: LANDED_COST_API,
        queryKey: LANDED_COST_QUERY,
        routeKey: 'ulid',
        successMessages: {
            post: 'Landed cost posted.',
            cancel: 'Landed cost posting cancelled.',
        },
        failedMessage: 'Failed to update landed cost.',
        onSuccess: () => onPosted?.(),
    });
}
