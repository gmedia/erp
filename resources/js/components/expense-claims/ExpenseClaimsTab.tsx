'use client';

import {
    EXPENSE_CLAIM_ENDPOINT,
    EXPENSE_CLAIM_ESS_ENDPOINT,
    EXPENSE_CLAIM_QUERY,
    EXPENSE_CLAIM_STATUSES,
    expenseClaimNumber,
} from '@/components/expense-claims/expense-claim-flow';
import { expenseClaimColumns } from '@/components/expense-claims/ExpenseClaimColumns';
import { ExpenseClaimDetailDialog } from '@/components/expense-claims/ExpenseClaimDetailDialog';
import { ExpenseClaimForm } from '@/components/expense-claims/ExpenseClaimForm';
import { TreasuryDocumentListTab } from '@/components/treasury/TreasuryDocumentListTab';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import { type ExpenseClaim } from '@/types/treasury';

interface ExpenseClaimsTabProps {
    viaEss: boolean;
    deepLinkItem?: ExpenseClaim | null;
    onDeepLinkClose?: () => void;
}

export function ExpenseClaimsTab({
    viaEss,
    deepLinkItem,
    onDeepLinkClose,
}: Readonly<ExpenseClaimsTabProps>) {
    const { t } = useTranslation();
    const { can } = usePermissions();

    return (
        <TreasuryDocumentListTab<ExpenseClaim, object>
            viaEss={viaEss}
            endpoint={
                viaEss ? EXPENSE_CLAIM_ESS_ENDPOINT : EXPENSE_CLAIM_ENDPOINT
            }
            queryKey={[EXPENSE_CLAIM_QUERY, viaEss ? 'ess' : 'all']}
            title={t('page.expense_claims.title')}
            i18nPrefix="page.expense_claims"
            statuses={EXPENSE_CLAIM_STATUSES}
            buildColumns={expenseClaimColumns}
            numberOf={expenseClaimNumber}
            canCreate={viaEss ? can('ess') : can('expense_claim.create')}
            canEdit={false}
            canDelete={can('expense_claim.delete')}
            deepLinkItem={deepLinkItem}
            onDeepLinkClose={onDeepLinkClose}
            renderForm={(props) => (
                <ExpenseClaimForm {...props} viaEss={viaEss} />
            )}
            renderDetail={(item, onClose) => (
                <ExpenseClaimDetailDialog
                    open
                    onClose={onClose}
                    claim={item}
                    viaEss={viaEss}
                />
            )}
        />
    );
}
