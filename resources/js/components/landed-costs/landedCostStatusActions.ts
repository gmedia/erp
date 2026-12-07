import { type StatusActionConfig } from '@/components/common/StatusActionDialog';
import { type LandedCost } from '@/types/landed-cost';

export type LandedCostStatusAction = 'post' | 'cancel';

type Translate = (key: string, fallback: string) => string;

/** Konfigurasi aksi status (post/cancel) bersama untuk baris tabel dan dialog detail. */
export function buildLandedCostStatusActions(
    item: Pick<LandedCost, 'status'>,
    canPost: boolean,
    tr: Translate,
): StatusActionConfig<LandedCostStatusAction>[] {
    const actions: StatusActionConfig<LandedCostStatusAction>[] = [];
    if (canPost && item.status === 'draft') {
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
    if (canPost && item.status === 'posted') {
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
    return actions;
}
