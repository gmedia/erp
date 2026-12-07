'use client';

import { InputField } from '@/components/common/InputField';
import SelectField from '@/components/common/SelectField';
import { SwitchField } from '@/components/common/SwitchField';
import { HrPayrollEntityForm } from '@/components/hr-payroll/HrPayrollEntityForm';
import { useTranslation } from '@/contexts/i18n-context';
import {
    type PayrollComponent,
    type PayrollComponentFormData,
} from '@/types/hr-payroll';
import { payrollComponentFormSchema } from '@/utils/hr-payroll-schemas';

interface PayrollComponentFormProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: PayrollComponent | null;
    onSubmit: (data: PayrollComponentFormData) => void;
    isLoading?: boolean;
}

const getDefaults = (
    entity?: PayrollComponent | null,
): PayrollComponentFormData => ({
    code: entity?.code ?? '',
    name: entity?.name ?? '',
    type: entity?.type ?? 'earning',
    calculation_type: entity?.calculation_type ?? 'fixed',
    is_taxable: entity?.is_taxable ?? true,
    is_bpjs_kesehatan_base: entity?.is_bpjs_kesehatan_base ?? false,
    is_bpjs_ketenagakerjaan_base: entity?.is_bpjs_ketenagakerjaan_base ?? false,
    is_fixed_allowance: entity?.is_fixed_allowance ?? false,
    sort_order: String(entity?.sort_order ?? 0),
    is_active: entity?.is_active ?? true,
});

const TYPE_OPTIONS = ['earning', 'deduction', 'benefit_in_kind'];
const CALCULATION_OPTIONS = ['fixed', 'prorated', 'overtime', 'manual'];

/** Kode dikunci saat ubah karena kalkulator payroll mengenali komponen lewat kodenya (mis. BASIC_SALARY). */
function PayrollComponentFields({ isEdit }: Readonly<{ isEdit: boolean }>) {
    const { t } = useTranslation();
    const prefix = 'form_fields.payroll_components';

    return (
        <>
            <InputField
                name="code"
                label={t(`${prefix}.code`)}
                placeholder={t(`${prefix}.code_placeholder`)}
                disabled={isEdit}
            />
            <InputField name="name" label={t(`${prefix}.name`)} />
            <SelectField
                name="type"
                label={t(`${prefix}.type`)}
                options={TYPE_OPTIONS.map((value) => ({
                    value,
                    label: t(`${prefix}.type_${value}`),
                }))}
            />
            <SelectField
                name="calculation_type"
                label={t(`${prefix}.calculation_type`)}
                options={CALCULATION_OPTIONS.map((value) => ({
                    value,
                    label: t(`${prefix}.calc_${value}`),
                }))}
            />
            <InputField
                name="sort_order"
                label={t(`${prefix}.sort_order`)}
                inputMode="numeric"
            />
            <SwitchField name="is_taxable" label={t(`${prefix}.is_taxable`)} />
            <SwitchField
                name="is_bpjs_kesehatan_base"
                label={t(`${prefix}.is_bpjs_kesehatan_base`)}
            />
            <SwitchField
                name="is_bpjs_ketenagakerjaan_base"
                label={t(`${prefix}.is_bpjs_ketenagakerjaan_base`)}
            />
            <SwitchField
                name="is_fixed_allowance"
                label={t(`${prefix}.is_fixed_allowance`)}
            />
            <SwitchField name="is_active" label={t(`${prefix}.is_active`)} />
        </>
    );
}

export function PayrollComponentForm(
    props: Readonly<PayrollComponentFormProps>,
) {
    const { t } = useTranslation();

    return (
        <HrPayrollEntityForm<PayrollComponentFormData, PayrollComponent>
            key={props.open ? (props.entity?.ulid ?? 'new') : 'closed'}
            {...props}
            schema={payrollComponentFormSchema}
            getDefaults={getDefaults}
            addTitle={t('form_fields.payroll_components.add_title')}
            editTitle={t('form_fields.payroll_components.edit_title')}
            lockedOnEdit={['code']}
        >
            {(isEdit) => <PayrollComponentFields isEdit={isEdit} />}
        </HrPayrollEntityForm>
    );
}
