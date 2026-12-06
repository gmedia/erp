'use client';

import { U6ApprovalDialog } from '@/components/tax/U6ApprovalDialog';
import { type ApproveTaxRuleU6FormData, type TaxRule } from '@/types/tax';

interface TaxRuleU6ApprovalDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: TaxRule | null;
    onSubmit: (data: ApproveTaxRuleU6FormData) => void;
    isLoading?: boolean;
}

export function TaxRuleU6ApprovalDialog(
    props: Readonly<TaxRuleU6ApprovalDialogProps>,
) {
    return (
        <U6ApprovalDialog<TaxRule>
            {...props}
            textPrefix="form_fields.tax_rules"
            titleKey="u6_title"
            titleFallback="Approve tax rule (U6)"
        />
    );
}
