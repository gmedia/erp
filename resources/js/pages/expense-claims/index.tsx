'use client';

import { ExpenseClaimsTab } from '@/components/expense-claims/ExpenseClaimsTab';
import { TreasuryDocumentPage } from '@/components/treasury/TreasuryDocumentPage';
import { useDeepLinkedDocument } from '@/components/treasury/useDeepLinkedDocument';
import { usePermissions } from '@/hooks/usePermissions';
import { type ExpenseClaim } from '@/types/treasury';

export default function ExpenseClaimsPage() {
    const { can } = usePermissions();
    const deepLink = useDeepLinkedDocument<ExpenseClaim>(
        '/api/expense-claims',
        '/expense-claims',
        { enabled: can('expense_claim') },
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
