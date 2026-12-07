'use client';

import { memo } from 'react';

import { StatusBadgeLabel } from '@/components/common/StatusBadgeLabel';
import { ViewField } from '@/components/common/ViewField';
import {
    ViewModalItemsTable,
    type ViewModalItemsTableColumn,
} from '@/components/common/ViewModalItemsTable';
import { expenseClaimPayable } from '@/components/expense-claims/expense-claim-flow';
import { useExpenseClaimFlow } from '@/components/expense-claims/useExpenseClaimFlow';
import { TreasuryActionInputDialog } from '@/components/treasury/TreasuryActionInputDialog';
import { TreasuryDocumentDetail } from '@/components/treasury/TreasuryDocumentDetail';
import { useTranslation } from '@/contexts/i18n-context';
import { type ExpenseClaim, type ExpenseClaimLine } from '@/types/treasury';
import { formatDateByRegionalSettings } from '@/utils/date-format';
import { formatTreasuryAmount } from '@/utils/treasury-helpers';

interface ExpenseClaimDetailDialogProps {
    open: boolean;
    onClose: () => void;
    claim: ExpenseClaim;
    viaEss: boolean;
}

function ExpenseClaimDetailContent({
    open,
    onClose,
    claim,
    viaEss,
}: Readonly<ExpenseClaimDetailDialogProps>) {
    const { t } = useTranslation();
    const flow = useExpenseClaimFlow();
    const money = (value: string) =>
        formatTreasuryAmount(value, claim.currency);

    const lineColumns: ViewModalItemsTableColumn<ExpenseClaimLine>[] = [
        {
            key: 'description',
            header: t('page.expense_claims.line_description'),
            render: (line) => (
                <>
                    {line.description}
                    <span className="block text-xs font-normal text-muted-foreground">
                        {line.expense_category?.name}
                    </span>
                </>
            ),
        },
        {
            key: 'date',
            header: t('page.expense_claims.line_date'),
            render: (line) => formatDateByRegionalSettings(line.expense_date),
        },
        {
            key: 'receipt',
            header: t('page.expense_claims.line_receipt'),
            render: (line) =>
                line.has_receipt
                    ? t('page.expense_claims.receipt_attached')
                    : t('page.expense_claims.receipt_missing'),
        },
        {
            key: 'amount',
            header: t('page.expense_claims.line_amount'),
            align: 'right',
            render: (line) => money(line.amount),
        },
    ];

    return (
        <TreasuryDocumentDetail
            open={open}
            onClose={onClose}
            title={t('page.expense_claims.detail_title')}
            description={claim.claim_number}
            item={claim}
            flow={flow}
            viaEss={viaEss}
            renderInputDialog={(action, context) => (
                <TreasuryActionInputDialog
                    kind="pay"
                    title={flow.titleOf(action)}
                    submitLabel={flow.confirmOf(action)}
                    currency={claim.currency}
                    documentRate={claim.exchange_rate}
                    remaining={expenseClaimPayable(claim)}
                    isProcessing={flow.processing}
                    onSubmit={(body) => flow.run(claim, action, viaEss, body)}
                    onClose={context.onClose}
                    onSuccess={context.onSuccess}
                />
            )}
        >
            <div className="grid gap-3 sm:grid-cols-2">
                <ViewField
                    label={t('page.expense_claims.number')}
                    value={claim.claim_number}
                />
                <ViewField
                    label={t('page.expense_claims.status')}
                    value={<StatusBadgeLabel status={claim.status} />}
                />
                <ViewField
                    label={t('page.expense_claims.employee')}
                    value={claim.employee?.name}
                />
                <ViewField
                    label={t('page.expense_claims.branch')}
                    value={claim.branch?.name}
                />
                <ViewField
                    label={t('page.expense_claims.claim_date')}
                    value={formatDateByRegionalSettings(claim.claim_date)}
                />
                <ViewField
                    label={t('page.expense_claims.cash_advance')}
                    value={claim.cash_advance?.advance_number}
                />
                <ViewField
                    label={t('page.expense_claims.total_amount')}
                    value={money(claim.total_amount)}
                />
                <ViewField
                    label={t('page.expense_claims.base_total_amount')}
                    value={formatTreasuryAmount(claim.base_total_amount, 'IDR')}
                />
                <ViewField
                    label={t('page.expense_claims.exchange_rate')}
                    value={
                        claim.currency === 'IDR'
                            ? t('page.expense_claims.rate_base')
                            : `${claim.currency} 1 = IDR ${claim.exchange_rate}`
                    }
                />
                <ViewField
                    label={t('page.expense_claims.posted_at')}
                    value={formatDateByRegionalSettings(claim.posted_at)}
                />
                {Number(claim.excess_return_amount) > 0 && (
                    <ViewField
                        label={t('page.expense_claims.excess_return')}
                        value={money(claim.excess_return_amount)}
                    />
                )}
                {Number(claim.excess_reimburse_amount) > 0 && (
                    <ViewField
                        label={t('page.expense_claims.excess_reimburse')}
                        value={money(claim.excess_reimburse_amount)}
                    />
                )}
                <ViewField
                    className="sm:col-span-2"
                    label={t('page.expense_claims.notes')}
                    value={claim.notes}
                />
                {claim.rejection_reason && (
                    <ViewField
                        className="sm:col-span-2"
                        label={t('page.expense_claims.rejection_reason')}
                        value={claim.rejection_reason}
                    />
                )}
            </div>
            <ViewModalItemsTable
                title={t('page.expense_claims.lines_title')}
                items={claim.lines}
                columns={lineColumns}
                minWidthClassName="min-w-[32rem]"
                getRowKey={(line) => line.id}
            />
        </TreasuryDocumentDetail>
    );
}

export const ExpenseClaimDetailDialog = memo<ExpenseClaimDetailDialogProps>(
    function ExpenseClaimDetailDialog(props) {
        return <ExpenseClaimDetailContent {...props} />;
    },
);
