'use client';

import { type StatusActionConfig } from '@/components/common/StatusActionDialog';
import { StatusRowActions } from '@/components/common/StatusRowActions';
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

type LandedCostAction = 'post' | 'cancel';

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
    const isPosted = item.status === 'posted';

    const actions: StatusActionConfig<LandedCostAction>[] = [];
    if (canPost && isDraft) {
        actions.push({
            action: 'post',
            label: tr('post', 'Post'),
            title: tr('post_title', 'Post this landed cost?'),
            description: tr(
                'post_description',
                'Landed cost will be allocated to the goods receipt items and journalized.',
            ),
            confirmLabel: tr('post_confirm', 'Yes, post'),
        });
    }
    if (canPost && isPosted) {
        actions.push({
            action: 'cancel',
            label: tr('cancel_post', 'Cancel Posting'),
            title: tr('cancel_title', 'Cancel this posted landed cost?'),
            description: tr(
                'cancel_description',
                'A reversing journal will be created and the allocation undone.',
            ),
            confirmLabel: tr('cancel_confirm', 'Yes, cancel posting'),
        });
    }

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
