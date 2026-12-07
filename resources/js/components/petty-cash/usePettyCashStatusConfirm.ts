'use client';

import { useState } from 'react';

import { type StatusActionConfig } from '@/components/common/StatusActionDialog';
import {
    type PettyCashTransactionAction,
    usePettyCashTransactionActions,
} from '@/components/petty-cash/usePettyCashTransactionActions';
import { usePermissions } from '@/hooks/usePermissions';
import { type PettyCashTransaction } from '@/types/treasury';

export function usePettyCashStatusConfirm(
    transaction: PettyCashTransaction,
    onSuccess?: () => void,
) {
    const { can } = usePermissions();
    const { run, processing, processingLabel, configFor } =
        usePettyCashTransactionActions();
    const [pending, setPending] = useState<PettyCashTransactionAction | null>(
        null,
    );

    const actions = configFor(transaction).filter(({ action }) =>
        action === 'post' ? can('petty_cash.post') : can('petty_cash.cancel'),
    );
    const config: StatusActionConfig<PettyCashTransactionAction> | undefined =
        actions.find(({ action }) => action === pending);

    const confirm = async () => {
        if (pending && (await run(transaction, pending))) {
            setPending(null);
            onSuccess?.();
        }
    };

    return {
        actions,
        pending,
        config,
        processing,
        processingLabel: pending ? processingLabel(pending) : '',
        select: setPending,
        cancelPending: () => setPending(null),
        confirm,
    };
}
