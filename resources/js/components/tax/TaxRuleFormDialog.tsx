'use client';

import { memo } from 'react';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import NameField from '@/components/common/NameField';
import SelectField, { type Option } from '@/components/common/SelectField';
import { SwitchField } from '@/components/common/SwitchField';
import {
    useFormOpenCycleKey,
    useTaxFormText,
} from '@/components/tax/useTaxFormText';
import { useEntityForm } from '@/hooks/useEntityForm';
import { type TaxRule, type TaxRuleFormData } from '@/types/tax';
import { taxRuleFormSchema } from '@/utils/schemas';

interface TaxRuleFormDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: TaxRule | null;
    onSubmit: (data: TaxRuleFormData) => void;
    isLoading?: boolean;
}

const FORM_PREFIX = 'form_fields.tax_rules';

const getTaxRuleFormDefaults = (entity?: TaxRule | null): TaxRuleFormData => {
    if (!entity) {
        return {
            tax_group_id: '',
            code: '',
            name: '',
            tax_type: 'ppn_output',
            tax_object_code: '',
            rate_percent: '',
            dpp_basis_type: 'full_price',
            dpp_multiplier: '1.00000000',
            is_inclusive: false,
            is_withholding: false,
            is_creditable: true,
            account_id: '',
            effective_from: '',
            effective_to: '',
            is_active: true,
        };
    }

    return {
        tax_group_id: String(entity.tax_group_id),
        code: entity.code,
        name: entity.name,
        tax_type: entity.tax_type,
        tax_object_code: entity.tax_object_code ?? '',
        rate_percent: entity.rate_percent,
        dpp_basis_type: entity.dpp_basis_type,
        dpp_multiplier: entity.dpp_multiplier,
        is_inclusive: entity.is_inclusive,
        is_withholding: entity.is_withholding,
        is_creditable: entity.is_creditable,
        account_id: String(entity.account_id),
        effective_from: entity.effective_from,
        effective_to: entity.effective_to ?? '',
        is_active: entity.is_active,
    };
};

function TaxRuleFormFields({ entity }: Readonly<{ entity?: TaxRule | null }>) {
    const { ft } = useTaxFormText(FORM_PREFIX);

    const taxTypeOptions: Option[] = [
        { value: 'ppn_output', label: ft('tax_type_ppn_output', 'PPN Output') },
        { value: 'ppn_input', label: ft('tax_type_ppn_input', 'PPN Input') },
        { value: 'pph_23', label: ft('tax_type_pph_23', 'PPh 23') },
        { value: 'pph_4_2', label: ft('tax_type_pph_4_2', 'PPh 4(2)') },
        { value: 'pph_22', label: ft('tax_type_pph_22', 'PPh 22') },
        { value: 'ppnbm', label: ft('tax_type_ppnbm', 'PPnBM') },
    ];

    const dppBasisOptions: Option[] = [
        {
            value: 'full_price',
            label: ft('dpp_basis_full_price', 'Full price'),
        },
        {
            value: 'dpp_nilai_lain',
            label: ft('dpp_basis_dpp_nilai_lain', 'DPP Nilai Lain'),
        },
        {
            value: 'custom_formula',
            label: ft('dpp_basis_custom_formula', 'Custom formula'),
        },
    ];

    return (
        <>
            <AsyncSelectField<{ id: number; code: string; name: string }>
                name="tax_group_id"
                label={ft('tax_group', 'Tax group')}
                url="/api/tax-groups?owned=1"
                placeholder={ft('tax_group_placeholder', 'Select a tax group')}
                labelFn={(group) => `${group.code} - ${group.name}`}
                initialLabel={
                    entity?.tax_group
                        ? `${entity.tax_group.code} - ${entity.tax_group.name}`
                        : undefined
                }
            />
            <InputField
                name="code"
                label={ft('code', 'Code')}
                placeholder={ft('code_placeholder', 'TAX-RULE-01')}
            />
            <NameField
                name="name"
                label={ft('name', 'Name')}
                placeholder={ft('name_placeholder', 'Rule name')}
            />
            <SelectField
                name="tax_type"
                label={ft('tax_type', 'Tax type')}
                options={taxTypeOptions}
            />
            <InputField
                name="tax_object_code"
                label={ft('tax_object_code', 'Tax object code')}
                placeholder={ft(
                    'tax_object_code_placeholder',
                    'Optional DJP object code',
                )}
            />
            <InputField
                name="rate_percent"
                label={ft('rate_percent', 'Rate (%)')}
                placeholder={ft('rate_percent_placeholder', '0.0000')}
                inputMode="decimal"
            />
            <SelectField
                name="dpp_basis_type"
                label={ft('dpp_basis_type', 'DPP basis')}
                options={dppBasisOptions}
            />
            <InputField
                name="dpp_multiplier"
                label={ft('dpp_multiplier', 'DPP multiplier')}
                placeholder={ft('dpp_multiplier_placeholder', '1.00000000')}
                inputMode="decimal"
            />
            <AsyncSelectField<{ code: string; name: string }>
                name="account_id"
                label={ft('account', 'GL account')}
                url="/api/accounts?is_active=1&has_children=0"
                placeholder={ft('account_placeholder', 'Select GL account')}
                labelFn={(account) => `${account.code} - ${account.name}`}
                initialLabel={
                    entity?.account
                        ? `${entity.account.code} - ${entity.account.name}`
                        : undefined
                }
            />
            <DatePickerField
                name="effective_from"
                label={ft('effective_from', 'Effective from')}
            />
            <DatePickerField
                name="effective_to"
                label={ft('effective_to', 'Effective until')}
            />
            <SwitchField
                name="is_inclusive"
                label={ft('is_inclusive', 'Tax-inclusive price')}
            />
            <SwitchField
                name="is_withholding"
                label={ft('is_withholding', 'Withholding tax')}
            />
            <SwitchField
                name="is_creditable"
                label={ft('is_creditable', 'Creditable')}
            />
            <SwitchField name="is_active" label={ft('is_active', 'Active')} />
        </>
    );
}

function TaxRuleFormInner({
    open,
    onOpenChange,
    entity,
    onSubmit,
    isLoading = false,
}: Readonly<TaxRuleFormDialogProps>) {
    const { tf } = useTaxFormText(FORM_PREFIX);
    const form = useEntityForm<TaxRuleFormData, TaxRule>({
        schema: taxRuleFormSchema,
        getDefaults: getTaxRuleFormDefaults,
        entity,
    });

    return (
        <EntityForm<TaxRuleFormData>
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={
                entity
                    ? tf('edit_title', 'Edit Tax Rule')
                    : tf('add_title', 'Add New Tax Rule')
            }
            onSubmit={onSubmit}
            isLoading={isLoading}
        >
            <TaxRuleFormFields entity={entity} />
        </EntityForm>
    );
}

/**
 * Setiap siklus buka dialog / ganti entity dipasang ulang (key) agar form dan
 * AsyncSelect (initialLabel) selalu mulai bersih, tanpa nilai atau error lama.
 * Remount terjadi saat dialog dibuka (open: false -> true) atau entity berganti.
 */
export const TaxRuleFormDialog = memo<TaxRuleFormDialogProps>(
    function TaxRuleFormDialog(props) {
        const formKey = useFormOpenCycleKey(
            props.open,
            props.entity?.ulid ?? 'create',
        );

        return <TaxRuleFormInner key={formKey} {...props} />;
    },
);
