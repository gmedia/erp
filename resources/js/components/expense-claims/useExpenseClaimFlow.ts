'use client';

import {
    EXPENSE_CLAIM_ACTIONS,
    EXPENSE_CLAIM_ENDPOINT,
    EXPENSE_CLAIM_ESS_ENDPOINT,
    EXPENSE_CLAIM_INVALIDATES,
    EXPENSE_CLAIM_QUERY,
    expenseClaimNumber,
    type ExpenseClaimAction,
} from '@/components/expense-claims/expense-claim-flow';
import { useTreasuryDocumentFlow } from '@/components/treasury/useTreasuryDocumentFlow';
import { type ExpenseClaim } from '@/types/treasury';

export function useExpenseClaimFlow() {
    return useTreasuryDocumentFlow<ExpenseClaim, ExpenseClaimAction>({
        i18nPrefix: 'page.expense_claims',
        endpoint: EXPENSE_CLAIM_ENDPOINT,
        essEndpoint: EXPENSE_CLAIM_ESS_ENDPOINT,
        queryKey: EXPENSE_CLAIM_QUERY,
        invalidateKeys: EXPENSE_CLAIM_INVALIDATES,
        definitions: EXPENSE_CLAIM_ACTIONS,
        numberOf: expenseClaimNumber,
    });
}
