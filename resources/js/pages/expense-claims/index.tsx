'use client';

import { ExpenseClaimsTab } from '@/components/expense-claims/ExpenseClaimsTab';
import { TreasuryDocumentPage } from '@/components/treasury/TreasuryDocumentPage';
import { useDeepLinkedDocument } from '@/components/treasury/useDeepLinkedDocument';
import { type ExpenseClaim } from '@/types/treasury';

export default function ExpenseClaimsPage() {
    const deepLink = useDeepLinkedDocument<ExpenseClaim>(
        '/api/expense-claims',
        '/expense-claims',
    );

    return (
        <TreasuryDocumentPage
            i18nPrefix="page.expense_claims"
            path="/expense-claims"
            permission="expense_claim"
            renderTab={(viaEss) => (
                <ExpenseClaimsTab
                    viaEss={viaEss}
                    deepLinkItem={viaEss ? null : deepLink.item}
                    onDeepLinkClose={deepLink.close}
                />
            )}
        />
    );
}
