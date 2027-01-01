'use client';

import { useEffect, useMemo } from 'react';
import { useFormContext, useWatch } from 'react-hook-form';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { useTranslation } from '@/contexts/i18n-context';
import { type TaxRule } from '@/types/tax';

export type TaxRuleDirection = 'purchase' | 'sales';

interface TaxRuleSelectFieldProps {
    readonly direction: TaxRuleDirection;
    readonly initialLabel?: string;
    readonly disabled?: boolean;
}

const DIRECTION_CONFIG: Record<
    TaxRuleDirection,
    { readonly url: string; readonly translationPrefix: string }
> = {
    purchase: {
        url: '/api/tax-rules?owned=1&is_active=1&is_withholding=0&exclude_tax_type=ppn_output',
        translationPrefix: 'supplier_bills',
    },
    sales: {
        url: '/api/tax-rules?owned=1&is_active=1&is_withholding=0&exclude_tax_type=ppn_input&is_u6_approved=1',
        translationPrefix: 'customer_invoices',
    },
};

export function formatTaxRuleLabel(
    rule: Pick<TaxRule, 'code' | 'name' | 'rate_percent' | 'dpp_multiplier'>,
): string {
    const rate = Number(rule.rate_percent ?? 0);
    const multiplier = Number(rule.dpp_multiplier ?? 1);
    const suffix =
        multiplier !== 1 ? `${rate}% × ${rule.dpp_multiplier}` : `${rate}%`;

    return `${rule.code} - ${rule.name} (${suffix})`;
}

export function TaxRuleSelectField({
    direction,
    initialLabel,
    disabled = false,
}: Readonly<TaxRuleSelectFieldProps>) {
    const { t } = useTranslation();
    const { setValue, getValues, control } = useFormContext();
    const selectedRuleId = useWatch({ control, name: 'tax_rule_id' });
    const { url, translationPrefix } = DIRECTION_CONFIG[direction];

    useEffect(() => {
        if (!selectedRuleId && getValues('tax_rule_label')) {
            setValue('tax_rule_label', '', { shouldDirty: true });
        }
    }, [selectedRuleId, getValues, setValue]);

    const leadingOption = useMemo(
        () => ({
            value: '',
            label: t(`${translationPrefix}.tax_rule_manual`),
        }),
        [t, translationPrefix],
    );

    const handleSelect = (rule: TaxRule) => {
        const options = { shouldDirty: true };
        setValue('tax_rule_label', `${rule.code} - ${rule.name}`, options);
        setValue('tax_percent', Number(rule.rate_percent ?? 0), options);
    };

    return (
        <AsyncSelectField<TaxRule>
            name="tax_rule_id"
            label={t(`${translationPrefix}.tax_rule`)}
            url={url}
            placeholder={t(`${translationPrefix}.tax_rule_placeholder`)}
            initialLabel={initialLabel || undefined}
            labelFn={formatTaxRuleLabel}
            valueFn={(rule) => String(rule.id)}
            leadingOption={leadingOption}
            onItemSelect={handleSelect}
            disabled={disabled}
        />
    );
}
