'use client';

import {
    CASH_ADVANCE_ACTIONS,
    CASH_ADVANCE_ENDPOINT,
    CASH_ADVANCE_ESS_ENDPOINT,
    CASH_ADVANCE_QUERY,
    cashAdvanceNumber,
    type CashAdvanceAction,
} from '@/components/cash-advances/cash-advance-flow';
import { useTreasuryDocumentFlow } from '@/components/treasury/useTreasuryDocumentFlow';
import { type CashAdvance } from '@/types/treasury';

export function useCashAdvanceFlow() {
    return useTreasuryDocumentFlow<CashAdvance, CashAdvanceAction>({
        i18nPrefix: 'page.cash_advances',
        endpoint: CASH_ADVANCE_ENDPOINT,
        essEndpoint: CASH_ADVANCE_ESS_ENDPOINT,
        queryKey: CASH_ADVANCE_QUERY,
        definitions: CASH_ADVANCE_ACTIONS,
        numberOf: cashAdvanceNumber,
    });
}
