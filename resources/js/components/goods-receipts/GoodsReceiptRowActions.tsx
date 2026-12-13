'use client';

import { type StatusActionConfig } from '@/components/common/StatusActionDialog';
import {
    type RowActionHandlers,
    StatusRowActions,
} from '@/components/common/StatusRowActions';
import { LabelText } from '@/components/common/TranslatedText';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { useEntityStatusAction } from '@/hooks/useEntityStatusAction';
import { useOfflineOperation } from '@/hooks/useOfflineOperation';
import { usePermissions } from '@/hooks/usePermissions';
import { type GoodsReceipt } from '@/types/goods-receipt';
import { Link } from 'react-router-dom';

type GoodsReceiptAction = 'cancel';

export function GoodsReceiptRowActions(
    props: Readonly<RowActionHandlers<GoodsReceipt>>,
) {
    const { can } = usePermissions();
    const { status, gr_number: grNumber } = props.item;
    const { run, processing } = useEntityStatusAction<
        GoodsReceipt,
        GoodsReceiptAction
    >({
        endpoint: '/api/goods-receipts',
        routeKey: 'ulid',
        queryKey: 'goods-receipts',
        successMessages: { cancel: 'Goods receipt cancelled.' },
        failedMessage: 'Failed to cancel goods receipt.',
        request: (_action, id) => ({
            method: 'put',
            url: `/api/goods-receipts/${id}`,
            body: { status: 'cancelled' },
        }),
    });

    const { isOnline } = useOfflineOperation();

    const actions: StatusActionConfig<GoodsReceiptAction>[] = [];
    if (can('goods_receipt.edit') && status === 'confirmed' && isOnline) {
        actions.push({
            action: 'cancel',
            label: 'Cancel Goods Receipt',
            title: 'Cancel this goods receipt?',
            description: `Goods receipt ${grNumber ?? ''} will be cancelled, its stock and journal reversed.`,
            confirmLabel: 'Yes, cancel',
        });
    }

    const extraItems =
        can('landed_cost') && status === 'confirmed'
            ? [
                  <DropdownMenuItem key="landed-costs" asChild>
                      <Link
                          to={`/landed-costs?goods_receipt_id=${props.item.id}`}
                      >
                          <LabelText
                              label={{
                                  key: 'page.landed_costs.title',
                                  fallback: 'Landed Costs',
                              }}
                          />
                      </Link>
                  </DropdownMenuItem>,
              ]
            : [];

    return (
        <StatusRowActions
            {...props}
            actions={actions}
            run={run}
            processing={processing}
            processingLabel="Cancelling..."
            extraItems={extraItems}
        />
    );
}
