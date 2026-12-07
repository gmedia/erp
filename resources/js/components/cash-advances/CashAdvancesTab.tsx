'use client';

import {
    CASH_ADVANCE_ENDPOINT,
    CASH_ADVANCE_ESS_ENDPOINT,
    CASH_ADVANCE_QUERY,
    CASH_ADVANCE_STATUSES,
    cashAdvanceNumber,
} from '@/components/cash-advances/cash-advance-flow';
import { cashAdvanceColumns } from '@/components/cash-advances/CashAdvanceColumns';
import { CashAdvanceDetailDialog } from '@/components/cash-advances/CashAdvanceDetailDialog';
import { CashAdvanceForm } from '@/components/cash-advances/CashAdvanceForm';
import { TreasuryDocumentListTab } from '@/components/treasury/TreasuryDocumentListTab';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import { type CashAdvance } from '@/types/treasury';

interface CashAdvancesTabProps {
    viaEss: boolean;
    deepLinkItem?: CashAdvance | null;
    onDeepLinkClose?: () => void;
}

export function CashAdvancesTab({
    viaEss,
    deepLinkItem,
    onDeepLinkClose,
}: Readonly<CashAdvancesTabProps>) {
    const { t } = useTranslation();
    const { can } = usePermissions();

    return (
        <TreasuryDocumentListTab<CashAdvance, object>
            viaEss={viaEss}
            endpoint={
                viaEss ? CASH_ADVANCE_ESS_ENDPOINT : CASH_ADVANCE_ENDPOINT
            }
            queryKey={[CASH_ADVANCE_QUERY, viaEss ? 'ess' : 'all']}
            title={t('page.cash_advances.title')}
            i18nPrefix="page.cash_advances"
            statuses={CASH_ADVANCE_STATUSES}
            buildColumns={cashAdvanceColumns}
            numberOf={cashAdvanceNumber}
            canCreate={viaEss ? can('ess') : can('cash_advance.create')}
            canEdit={can('cash_advance.edit')}
            canDelete={can('cash_advance.delete')}
            deepLinkItem={deepLinkItem}
            onDeepLinkClose={onDeepLinkClose}
            renderForm={(props) => (
                <CashAdvanceForm {...props} viaEss={viaEss} />
            )}
            renderDetail={(item, onClose) => (
                <CashAdvanceDetailDialog
                    open
                    onClose={onClose}
                    advance={item}
                    viaEss={viaEss}
                />
            )}
        />
    );
}
