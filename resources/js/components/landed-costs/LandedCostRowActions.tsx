'use client';

import { type StatusActionConfig } from '@/components/common/StatusActionDialog';
import { StatusRowActions } from '@/components/common/StatusRowActions';
import { useLandedCostStatusAction } from '@/components/landed-costs/useLandedCostStatusAction';
import { type LandedCost } from '@/types/landed-cost';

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

    const isDraft = item.status === 'draft';
    const isPosted = item.status === 'posted';

    const actions: StatusActionConfig<LandedCostAction>[] = [];
    if (canPost && isDraft) {
        actions.push({
            action: 'post',
            label: 'Post',
            title: 'Post this landed cost?',
            description: `Landed cost ${item.landed_cost_number} will be allocated to the goods receipt items and journalized.`,
            confirmLabel: 'Yes, post',
        });
    }
    if (canPost && isPosted) {
        actions.push({
            action: 'cancel',
            label: 'Cancel Posting',
            title: 'Cancel this posted landed cost?',
            description: `A reversing journal will be created for ${item.landed_cost_number} and the allocation undone.`,
            confirmLabel: 'Yes, cancel posting',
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
            processingLabel="Processing..."
        />
    );
}
