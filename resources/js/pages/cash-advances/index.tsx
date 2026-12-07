'use client';

import { CashAdvancesTab } from '@/components/cash-advances/CashAdvancesTab';
import { TreasuryDocumentPage } from '@/components/treasury/TreasuryDocumentPage';
import { useDeepLinkedDocument } from '@/components/treasury/useDeepLinkedDocument';
import { type CashAdvance } from '@/types/treasury';

export default function CashAdvancesPage() {
    const deepLink = useDeepLinkedDocument<CashAdvance>(
        '/api/cash-advances',
        '/cash-advances',
    );

    return (
        <TreasuryDocumentPage
            i18nPrefix="page.cash_advances"
            path="/cash-advances"
            permission="cash_advance"
            renderTab={(viaEss) => (
                <CashAdvancesTab
                    viaEss={viaEss}
                    deepLinkItem={viaEss ? null : deepLink.item}
                    onDeepLinkClose={deepLink.close}
                />
            )}
        />
    );
}
