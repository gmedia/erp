'use client';

import { CashAdvancesTab } from '@/components/cash-advances/CashAdvancesTab';
import { TreasuryDocumentPage } from '@/components/treasury/TreasuryDocumentPage';
import { useDeepLinkedDocument } from '@/components/treasury/useDeepLinkedDocument';
import { usePermissions } from '@/hooks/usePermissions';
import { type CashAdvance } from '@/types/treasury';

export default function CashAdvancesPage() {
    const { can } = usePermissions();
    const deepLink = useDeepLinkedDocument<CashAdvance>(
        '/api/cash-advances',
        '/cash-advances',
        { enabled: can('cash_advance') },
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
