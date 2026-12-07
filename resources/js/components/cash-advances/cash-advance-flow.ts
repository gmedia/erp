'use client';

import { type TreasuryActionDefinition } from '@/components/treasury/useTreasuryDocumentFlow';
import { type CashAdvance } from '@/types/treasury';

export type CashAdvanceAction =
    | 'submit'
    | 'disburse'
    | 'return-excess'
    | 'cancel';

export const CASH_ADVANCE_ENDPOINT = '/api/cash-advances';
export const CASH_ADVANCE_ESS_ENDPOINT = '/api/ess/cash-advances';
export const CASH_ADVANCE_QUERY = 'cash-advances';

export const CASH_ADVANCE_STATUSES = [
    'draft',
    'pending_approval',
    'approved',
    'disbursed',
    'partially_settled',
    'settled',
    'cancelled',
] as const;

/** Aksi workflow uang muka: izin granular sinkron dengan middleware `routes/api/treasury-expenses.php`. */
export const CASH_ADVANCE_ACTIONS: readonly TreasuryActionDefinition<CashAdvanceAction>[] =
    [
        {
            action: 'submit',
            permission: 'cash_advance.create',
            statuses: ['draft'],
            ess: true,
        },
        {
            action: 'disburse',
            permission: 'cash_advance.disburse',
            statuses: ['approved'],
            input: true,
        },
        {
            action: 'return-excess',
            permission: 'cash_advance.settle',
            statuses: ['disbursed', 'partially_settled'],
            input: true,
        },
        {
            action: 'cancel',
            permission: 'cash_advance.cancel',
            statuses: ['draft', 'pending_approval', 'approved', 'disbursed'],
            ess: true,
            essStatuses: ['draft', 'pending_approval'],
        },
    ];

export const cashAdvanceNumber = (item: CashAdvance): string =>
    item.advance_number;
