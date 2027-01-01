'use client';

import {
    formatTaxRuleLabel,
    TaxRuleSelectField,
} from '@/components/common/TaxRuleSelectField';

interface PurchaseTaxRuleSelectFieldProps {
    readonly initialLabel?: string;
    readonly disabled?: boolean;
}

export const formatPurchaseTaxRuleLabel = formatTaxRuleLabel;

export function PurchaseTaxRuleSelectField({
    initialLabel,
    disabled = false,
}: Readonly<PurchaseTaxRuleSelectFieldProps>) {
    return (
        <TaxRuleSelectField
            direction="purchase"
            initialLabel={initialLabel}
            disabled={disabled}
        />
    );
}
