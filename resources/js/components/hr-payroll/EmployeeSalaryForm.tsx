'use client';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { DatePickerField } from '@/components/common/DatePickerField';
import { InputField } from '@/components/common/InputField';
import { SwitchField } from '@/components/common/SwitchField';
import { HrPayrollEntityForm } from '@/components/hr-payroll/HrPayrollEntityForm';
import { useTranslation } from '@/contexts/i18n-context';
import {
    type EmployeeSalaryComponent,
    type EmployeeSalaryComponentFormData,
} from '@/types/hr-payroll';
import { employeeSalaryComponentFormSchema } from '@/utils/hr-payroll-schemas';

interface EmployeeSalaryFormProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: EmployeeSalaryComponent | null;
    onSubmit: (data: EmployeeSalaryComponentFormData) => void;
    isLoading?: boolean;
}

type NamedOption = { id: number } & Record<string, string | number>;

const getDefaults = (
    entity?: EmployeeSalaryComponent | null,
): EmployeeSalaryComponentFormData => ({
    employee_id: entity ? String(entity.employee_id) : '',
    payroll_component_id: entity ? String(entity.payroll_component_id) : '',
    amount: entity?.amount ?? '',
    effective_from: entity?.effective_from ?? '',
    effective_to: entity?.effective_to ?? '',
    is_active: entity?.is_active ?? true,
    notes: entity?.notes ?? '',
});

function EmployeeSalaryFields({
    entity,
}: Readonly<{ entity?: EmployeeSalaryComponent | null }>) {
    const { t } = useTranslation();
    const prefix = 'form_fields.employee_salary_components';

    return (
        <>
            <AsyncSelectField<NamedOption>
                name="employee_id"
                label={t(`${prefix}.employee`)}
                url="/api/employees"
                placeholder={t(`${prefix}.employee_placeholder`)}
                labelFn={(item) => String(item.name ?? item.id)}
                initialLabel={entity?.employee?.name}
            />
            <AsyncSelectField<NamedOption>
                name="payroll_component_id"
                label={t(`${prefix}.component`)}
                url="/api/payroll-components"
                placeholder={t(`${prefix}.component_placeholder`)}
                labelFn={(item) =>
                    `${String(item.code ?? '')} ${String(item.name ?? item.id)}`.trim()
                }
                initialLabel={
                    entity?.payroll_component
                        ? `${entity.payroll_component.code} ${entity.payroll_component.name}`
                        : undefined
                }
            />
            <InputField
                name="amount"
                label={t(`${prefix}.amount`)}
                inputMode="decimal"
            />
            <DatePickerField
                name="effective_from"
                label={t(`${prefix}.effective_from`)}
            />
            <DatePickerField
                name="effective_to"
                label={t(`${prefix}.effective_to`)}
            />
            <InputField name="notes" label={t(`${prefix}.notes`)} />
            <SwitchField name="is_active" label={t(`${prefix}.is_active`)} />
        </>
    );
}

export function EmployeeSalaryForm(props: Readonly<EmployeeSalaryFormProps>) {
    const { t } = useTranslation();

    return (
        <HrPayrollEntityForm<
            EmployeeSalaryComponentFormData,
            EmployeeSalaryComponent
        >
            key={props.open ? (props.entity?.ulid ?? 'new') : 'closed'}
            {...props}
            schema={employeeSalaryComponentFormSchema}
            getDefaults={getDefaults}
            addTitle={t('form_fields.employee_salary_components.add_title')}
            editTitle={t('form_fields.employee_salary_components.edit_title')}
        >
            {() => <EmployeeSalaryFields entity={props.entity} />}
        </HrPayrollEntityForm>
    );
}
