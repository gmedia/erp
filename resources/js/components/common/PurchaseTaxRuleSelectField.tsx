'use client';

import { useEffect, useMemo } from 'react';
import { useFormContext, useWatch } from 'react-hook-form';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { useTranslation } from '@/contexts/i18n-context';
import { type TaxRule } from '@/types/tax';

interface PurchaseTaxRuleSelectFieldProps {
    readonly initialLabel?: string;
    readonly disabled?: boolean;
}

export function formatPurchaseTaxRuleLabel(
    rule: Pick<TaxRule, 'code' | 'name' | 'rate_percent' | 'dpp_multiplier'>,
): string {
    const rate = Number(rule.rate_percent ?? 0);
    const multiplier = Number(rule.dpp_multiplier ?? 1);
    const suffix =
        multiplier !== 1 ? `${rate}% × ${rule.dpp_multiplier}` : `${rate}%`;

    return `${rule.code} - ${rule.name} (${suffix})`;
}

export function PurchaseTaxRuleSelectField({
    initialLabel,
    disabled = false,
}: Readonly<PurchaseTaxRuleSelectFieldProps>) {
    const { t } = useTranslation();
    const { setValue, getValues, control } = useFormContext();
    const selectedRuleId = useWatch({ control, name: 'tax_rule_id' });

    useEffect(() => {
        if (!selectedRuleId && getValues('tax_rule_label')) {
            setValue('tax_rule_label', '', { shouldDirty: true });
        }
    }, [selectedRuleId, getValues, setValue]);

    const leadingOption = useMemo(
        () => ({
            value: '',
            label: t('supplier_bills.tax_rule_manual'),
        }),
        [t],
    );

    const handleSelect = (rule: TaxRule) => {
        const options = { shouldDirty: true };
        setValue('tax_rule_label', `${rule.code} - ${rule.name}`, options);
        setValue('tax_percent', Number(rule.rate_percent ?? 0), options);
    };

    return (
        <AsyncSelectField<TaxRule>
            name="tax_rule_id"
            label={t('supplier_bills.tax_rule')}
            url="/api/tax-rules?owned=1&is_active=1&is_withholding=0&exclude_tax_type=ppn_output"
            placeholder={t('supplier_bills.tax_rule_placeholder')}
            initialLabel={initialLabel || undefined}
            labelFn={formatPurchaseTaxRuleLabel}
            valueFn={(rule) => String(rule.id)}
            leadingOption={leadingOption}
            onItemSelect={handleSelect}
            disabled={disabled}
        />
    );
}
