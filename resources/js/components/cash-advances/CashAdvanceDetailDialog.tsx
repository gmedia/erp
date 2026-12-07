'use client';

import { memo } from 'react';

import { useCashAdvanceFlow } from '@/components/cash-advances/useCashAdvanceFlow';
import { StatusBadgeLabel } from '@/components/common/StatusBadgeLabel';
import { ViewField } from '@/components/common/ViewField';
import { TreasuryActionInputDialog } from '@/components/treasury/TreasuryActionInputDialog';
import { TreasuryDocumentDetail } from '@/components/treasury/TreasuryDocumentDetail';
import { useTranslation } from '@/contexts/i18n-context';
import { type CashAdvance } from '@/types/treasury';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import {
    advanceRemaining,
    formatTreasuryAmount,
} from '@/utils/treasury-helpers';

interface CashAdvanceDetailDialogProps {
    open: boolean;
    onClose: () => void;
    advance: CashAdvance;
    viaEss: boolean;
}

function CashAdvanceDetailContent({
    open,
    onClose,
    advance,
    viaEss,
}: Readonly<CashAdvanceDetailDialogProps>) {
    const { t } = useTranslation();
    const flow = useCashAdvanceFlow();
    const money = (value: string) =>
        formatTreasuryAmount(value, advance.currency);

    return (
        <TreasuryDocumentDetail
            open={open}
            onClose={onClose}
            title={t('page.cash_advances.detail_title')}
            description={advance.advance_number}
            item={advance}
            flow={flow}
            viaEss={viaEss}
            renderInputDialog={(action, context) => (
                <TreasuryActionInputDialog
                    kind={action === 'disburse' ? 'disburse' : 'return_excess'}
                    title={flow.titleOf(action)}
                    submitLabel={flow.confirmOf(action)}
                    currency={advance.currency}
                    documentRate={advance.exchange_rate}
                    remaining={advanceRemaining(advance)}
                    isProcessing={flow.processing}
                    onSubmit={(body) => flow.run(advance, action, viaEss, body)}
                    onClose={context.onClose}
                    onSuccess={context.onSuccess}
                />
            )}
        >
            <div className="grid gap-3 sm:grid-cols-2">
                <ViewField
                    label={t('page.cash_advances.number')}
                    value={advance.advance_number}
                />
                <ViewField
                    label={t('page.cash_advances.status')}
                    value={<StatusBadgeLabel status={advance.status} />}
                />
                <ViewField
                    label={t('page.cash_advances.employee')}
                    value={advance.employee?.name}
                />
                <ViewField
                    label={t('page.cash_advances.branch')}
                    value={advance.branch?.name}
                />
                <ViewField
                    label={t('page.cash_advances.request_date')}
                    value={formatDateByRegionalSettings(advance.request_date)}
                />
                <ViewField
                    label={t('page.cash_advances.needed_date')}
                    value={formatDateByRegionalSettings(advance.needed_date)}
                />
                <ViewField
                    label={t('page.cash_advances.amount')}
                    value={money(advance.amount)}
                />
                <ViewField
                    label={t('page.cash_advances.exchange_rate')}
                    value={
                        advance.currency === 'IDR'
                            ? t('page.cash_advances.rate_base')
                            : `${advance.currency} 1 = IDR ${advance.exchange_rate}`
                    }
                />
                <ViewField
                    label={t('page.cash_advances.base_amount')}
                    value={formatTreasuryAmount(advance.base_amount, 'IDR')}
                />
                <ViewField
                    label={t('page.cash_advances.settled_amount')}
                    value={money(advance.settled_amount)}
                />
                <ViewField
                    label={t('page.cash_advances.returned_amount')}
                    value={money(advance.returned_amount)}
                />
                <ViewField
                    label={t('page.cash_advances.remaining')}
                    value={money(advanceRemaining(advance))}
                />
                <ViewField
                    label={t('page.cash_advances.payment_account')}
                    value={
                        advance.payment_account
                            ? `${advance.payment_account.code} ${advance.payment_account.name}`
                            : null
                    }
                />
                <ViewField
                    label={t('page.cash_advances.disbursed_at')}
                    value={formatDateByRegionalSettings(advance.disbursed_at)}
                />
                <ViewField
                    className="sm:col-span-2"
                    label={t('page.cash_advances.purpose')}
                    value={advance.purpose}
                />
                {advance.rejection_reason && (
                    <ViewField
                        className="sm:col-span-2"
                        label={t('page.cash_advances.rejection_reason')}
                        value={advance.rejection_reason}
                    />
                )}
            </div>
        </TreasuryDocumentDetail>
    );
}

export const CashAdvanceDetailDialog = memo<CashAdvanceDetailDialogProps>(
    function CashAdvanceDetailDialog(props) {
        return <CashAdvanceDetailContent {...props} />;
    },
);
