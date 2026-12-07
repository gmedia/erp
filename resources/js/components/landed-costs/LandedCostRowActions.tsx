'use client';

import { StatusRowActions } from '@/components/common/StatusRowActions';
import { buildLandedCostStatusActions } from '@/components/landed-costs/landedCostStatusActions';
import { useLandedCostStatusAction } from '@/components/landed-costs/useLandedCostStatusAction';
import { useTranslation } from '@/contexts/i18n-context';
import { type LandedCost } from '@/types/landed-cost';
import { translateOr } from '@/utils/i18nFallback';

export type LandedCostRowActionsProps = {
    item: LandedCost;
    canView: boolean;
    canEdit: boolean;
    canDelete: boolean;
    canPost: boolean;
    onView: (item: LandedCost) => void;
    onEdit: (item: LandedCost) => void;
    onDelete: (item: LandedCost) => void;
    onPosted: () => void;
};

export function LandedCostRowActions({
    item,
    canView,
    canEdit,
    canDelete,
    canPost,
    onView,
    onEdit,
    onDelete,
    onPosted,
}: Readonly<LandedCostRowActionsProps>) {
    const { run, processing } = useLandedCostStatusAction({ onPosted });
    const { t } = useTranslation();
    const tr = (key: string, fallback: string) =>
        translateOr(t, `page.landed_costs.${key}`, fallback);

    const isDraft = item.status === 'draft';
    const actions = buildLandedCostStatusActions(item, canPost, tr);

    return (
        <StatusRowActions
            item={item}
            onView={canView ? onView : undefined}
            onEdit={canEdit && isDraft ? onEdit : undefined}
            onDelete={canDelete && isDraft ? onDelete : undefined}
            actions={actions}
            run={run}
            processing={processing}
            processingLabel={translateOr(
                t,
                'common.processing',
                'Processing...',
            )}
        />
    );
}
