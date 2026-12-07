'use client';

import {
    type RowActionHandlers,
    StatusRowActions,
} from '@/components/common/StatusRowActions';
import { usePettyCashTransactionActions } from '@/components/petty-cash/usePettyCashTransactionActions';
import { usePermissions } from '@/hooks/usePermissions';
import { type PettyCashTransaction } from '@/types/treasury';

export function PettyCashTransactionRowActions(
    props: Readonly<RowActionHandlers<PettyCashTransaction>>,
) {
    const { can } = usePermissions();
    const { run, processing, processingLabel, configFor } =
        usePettyCashTransactionActions();

    const actions = configFor(props.item).filter(({ action }) =>
        action === 'post' ? can('petty_cash.post') : can('petty_cash.cancel'),
    );

    const isDraft = props.item.status === 'draft';

    return (
        <StatusRowActions
            item={props.item}
            onView={props.onView}
            onEdit={isDraft ? props.onEdit : undefined}
            onDelete={isDraft ? props.onDelete : undefined}
            actions={actions}
            run={run}
            processing={processing}
            processingLabel={processingLabel}
        />
    );
}
