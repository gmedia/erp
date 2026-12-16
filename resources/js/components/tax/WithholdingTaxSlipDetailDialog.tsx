'use client';

import { memo } from 'react';

import { StatusText } from '@/components/common/StatusBadgeLabel';
import { TranslatedText } from '@/components/common/TranslatedText';
import { ViewField } from '@/components/common/ViewField';
import { ViewModalShell } from '@/components/common/ViewModalShell';
import {
    canDeleteWithholdingTaxSlip,
    canEditWithholdingTaxSlip,
    canIssueWithholdingTaxSlip,
    canVoidWithholdingTaxSlip,
} from '@/components/tax/withholdingTaxSlipStatusRules';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import { type WithholdingTaxSlip } from '@/types/tax';
import { formatCurrency } from '@/utils/formatters';

export interface WithholdingTaxSlipDetailActions {
    canEdit: boolean;
    canDelete: boolean;
    onEdit: (slip: WithholdingTaxSlip) => void;
    onDelete: (slip: WithholdingTaxSlip) => void;
    onIssue: (slip: WithholdingTaxSlip) => void;
    onVoid: (slip: WithholdingTaxSlip) => void;
}

interface WithholdingTaxSlipDetailDialogProps {
    open: boolean;
    onClose: () => void;
    slip: WithholdingTaxSlip | null;
    actions: WithholdingTaxSlipDetailActions;
}

function WithholdingTaxSlipDetailFooter({
    slip,
    actions,
}: Readonly<{
    slip: WithholdingTaxSlip;
    actions: WithholdingTaxSlipDetailActions;
}>) {
    return (
        <div className="flex flex-wrap justify-end gap-2">
            {actions.canEdit && canEditWithholdingTaxSlip(slip) && (
                <Button
                    type="button"
                    variant="outline"
                    onClick={() => actions.onEdit(slip)}
                >
                    <TranslatedText k="common.edit" fallback="Edit" />
                </Button>
            )}
            {actions.canDelete && canDeleteWithholdingTaxSlip(slip) && (
                <Button
                    type="button"
                    variant="destructive-soft"
                    onClick={() => actions.onDelete(slip)}
                >
                    <TranslatedText k="common.delete" fallback="Delete" />
                </Button>
            )}
            {actions.canEdit && canIssueWithholdingTaxSlip(slip) && (
                <Button type="button" onClick={() => actions.onIssue(slip)}>
                    <TranslatedText
                        k="withholding_tax_slips.action_issue"
                        fallback="Issue"
                    />
                </Button>
            )}
            {actions.canEdit && canVoidWithholdingTaxSlip(slip) && (
                <Button
                    type="button"
                    variant="outline"
                    onClick={() => actions.onVoid(slip)}
                >
                    <TranslatedText
                        k="withholding_tax_slips.action_void"
                        fallback="Void"
                    />
                </Button>
            )}
        </div>
    );
}

export const WithholdingTaxSlipDetailDialog =
    memo<WithholdingTaxSlipDetailDialogProps>(
        function WithholdingTaxSlipDetailDialog({
            open,
            onClose,
            slip,
            actions,
        }) {
            const { t } = useTranslation();

            if (!slip) {
                return null;
            }

            return (
                <ViewModalShell
                    open={open}
                    onClose={onClose}
                    title={slip.slip_number}
                    description={t('common.view_details')}
                    footer={
                        <WithholdingTaxSlipDetailFooter
                            slip={slip}
                            actions={actions}
                        />
                    }
                >
                    <div className="grid gap-3 py-2 sm:grid-cols-2">
                        <ViewField
                            label={t('column.status')}
                            value={<StatusText status={slip.status} />}
                        />
                        <ViewField
                            label={t('column.slip_date')}
                            value={slip.slip_date}
                        />
                        <ViewField
                            label={t('column.counterparty')}
                            value={slip.counterparty_name}
                        />
                        <ViewField
                            label={t('withholding_tax_slips.dpp')}
                            value={formatCurrency(slip.dpp_amount)}
                        />
                        <ViewField
                            label={t('withholding_tax_slips.withholding')}
                            value={formatCurrency(slip.withholding_amount_idr)}
                        />
                        <ViewField
                            label={t('withholding_tax_slips.npwp')}
                            value={slip.counterparty_npwp_16}
                        />
                    </div>
                </ViewModalShell>
            );
        },
    );
