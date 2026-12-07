'use client';

import { type TreasuryActionDefinition } from '@/components/treasury/useTreasuryDocumentFlow';
import { type ExpenseClaim } from '@/types/treasury';

export type ExpenseClaimAction = 'submit' | 'post' | 'pay' | 'cancel';

export const EXPENSE_CLAIM_ENDPOINT = '/api/expense-claims';
export const EXPENSE_CLAIM_ESS_ENDPOINT = '/api/ess/expense-claims';
export const EXPENSE_CLAIM_QUERY = 'expense-claims';
/** Posting/pembatalan klaim mengubah sisa uang muka: daftar uang muka ikut disegarkan. */
export const EXPENSE_CLAIM_INVALIDATES = ['cash-advances'] as const;

export const EXPENSE_CLAIM_STATUSES = [
    'draft',
    'pending_approval',
    'approved',
    'posted',
    'paid',
    'rejected',
    'cancelled',
] as const;

/** Aksi workflow klaim: izin granular sinkron dengan middleware `routes/api/treasury-expenses.php`. */
export const EXPENSE_CLAIM_ACTIONS: readonly TreasuryActionDefinition<ExpenseClaimAction>[] =
    [
        {
            action: 'submit',
            permission: 'expense_claim.create',
            statuses: ['draft', 'rejected'],
            ess: true,
        },
        {
            action: 'post',
            permission: 'expense_claim.post',
            statuses: ['approved'],
        },
        {
            action: 'pay',
            permission: 'expense_claim.pay',
            statuses: ['posted'],
            input: true,
        },
        {
            action: 'cancel',
            permission: 'expense_claim.cancel',
            statuses: [
                'draft',
                'pending_approval',
                'approved',
                'posted',
                'paid',
                'rejected',
            ],
            ess: true,
            essStatuses: ['draft', 'pending_approval', 'rejected'],
        },
    ];

export const expenseClaimNumber = (item: ExpenseClaim): string =>
    item.claim_number;

/** Jumlah yang dibayarkan ke karyawan: kelebihan reimburse bila ada, selain itu total klaim. */
export const expenseClaimPayable = (claim: ExpenseClaim): string =>
    Number(claim.excess_reimburse_amount) > 0
        ? claim.excess_reimburse_amount
        : claim.total_amount;
