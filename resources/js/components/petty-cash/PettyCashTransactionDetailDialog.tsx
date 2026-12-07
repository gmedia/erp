'use client';

import { memo } from 'react';

import { StatusActionDialog } from '@/components/common/StatusActionDialog';
import { StatusBadgeLabel } from '@/components/common/StatusBadgeLabel';
import { ViewField } from '@/components/common/ViewField';
import { ViewModalShell } from '@/components/common/ViewModalShell';
import { usePettyCashStatusConfirm } from '@/components/petty-cash/usePettyCashStatusConfirm';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import { type PettyCashTransaction } from '@/types/treasury';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import { formatCurrencyByRegionalSettings } from '@/utils/number-format';

interface PettyCashTransactionDetailDialogProps {
    open: boolean;
    onClose: () => void;
    transaction: PettyCashTransaction;
}

function PettyCashTransactionDetailContent({
    open,
    onClose,
    transaction,
}: Readonly<PettyCashTransactionDetailDialogProps>) {
    const { t } = useTranslation();
    const status = usePettyCashStatusConfirm(transaction, onClose);

    return (
        <>
            <ViewModalShell
                open={open}
                onClose={onClose}
                title={t('page.petty_cash.transaction_detail')}
                description={transaction.transaction_number ?? ''}
                footer={status.actions.map(({ action, label }) => (
                    <Button
                        key={action}
                        type="button"
                        variant="outline"
                        onClick={() => status.select(action)}
                    >
                        {label}
                    </Button>
                ))}
            >
                <div className="grid gap-3 sm:grid-cols-2">
                    <ViewField
                        label={t('page.petty_cash.transaction_number')}
                        value={transaction.transaction_number}
                    />
                    <ViewField
                        label={t('page.petty_cash.fund')}
                        value={transaction.fund?.name}
                    />
                    <ViewField
                        label={t('page.petty_cash.status')}
                        value={<StatusBadgeLabel status={transaction.status} />}
                    />
                    <ViewField
                        label={t('page.petty_cash.date')}
                        value={formatDateByRegionalSettings(
                            transaction.transaction_date,
                        )}
                    />
                    <ViewField
                        label={t('page.petty_cash.amount')}
                        value={formatCurrencyByRegionalSettings(
                            transaction.amount,
                        )}
                    />
                    <ViewField
                        label={t('page.petty_cash.receipt')}
                        value={
                            transaction.has_receipt
                                ? t('page.petty_cash.receipt_attached')
                                : t('page.petty_cash.receipt_missing')
                        }
                    />
                    <ViewField
                        label={t('page.petty_cash.description_label')}
                        value={transaction.description}
                    />
                </div>
            </ViewModalShell>

            <StatusActionDialog
                config={status.config}
                processing={status.processing}
                processingLabel={status.processingLabel}
                onConfirm={() => void status.confirm()}
                onCancel={status.cancelPending}
            />
        </>
    );
}

export const PettyCashTransactionDetailDialog =
    memo<PettyCashTransactionDetailDialogProps>(
        function PettyCashTransactionDetailDialog(props) {
            return <PettyCashTransactionDetailContent {...props} />;
        },
    );
