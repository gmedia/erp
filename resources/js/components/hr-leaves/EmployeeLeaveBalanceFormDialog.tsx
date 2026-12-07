'use client';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import { useTranslatableText } from '@/components/common/TranslatedText';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import {
    type EmployeeLeaveBalance,
    type EmployeeLeaveBalanceFormData,
} from '@/types/hr-leave';
import { employeeLeaveBalanceFormSchema } from '@/utils/schemas';
import { memo } from 'react';
import { hrLeaveLabel } from './hrLeaveColumns';

type NamedOption = { id: number } & Record<string, string | number>;

interface EmployeeLeaveBalanceFormDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: EmployeeLeaveBalance | null;
    onSubmit: (data: EmployeeLeaveBalanceFormData) => void;
    isLoading?: boolean;
}

const emptyForm = (): EmployeeLeaveBalanceFormData => ({
    employee_id: '',
    leave_type_id: '',
    year: String(new Date().getFullYear()),
    entitled_days: '0',
    carried_over_days: '0',
    used_days: '0',
    pending_days: '0',
});

const getEmployeeLeaveBalanceFormDefaults = (
    entity?: EmployeeLeaveBalance | null,
): EmployeeLeaveBalanceFormData => {
    if (!entity) {
        return emptyForm();
    }

    return {
        employee_id: String(entity.employee_id),
        leave_type_id: String(entity.leave_type_id),
        year: String(entity.year),
        entitled_days: entity.entitled_days,
        carried_over_days: entity.carried_over_days,
        used_days: entity.used_days,
        pending_days: entity.pending_days,
    };
};

function EmployeeLeaveBalanceFormInner({
    open,
    onOpenChange,
    entity,
    onSubmit,
    isLoading = false,
}: Readonly<EmployeeLeaveBalanceFormDialogProps>) {
    const { t } = useTranslation();
    const form = useEntityForm<
        EmployeeLeaveBalanceFormData,
        EmployeeLeaveBalance
    >({
        schema: employeeLeaveBalanceFormSchema,
        getDefaults: getEmployeeLeaveBalanceFormDefaults,
        entity,
    });
    const title = useTranslatableText(
        entity
            ? hrLeaveLabel('edit_balance', 'Edit Leave Balance')
            : hrLeaveLabel('add_balance', 'Add Leave Balance'),
    );

    return (
        <EntityForm<EmployeeLeaveBalanceFormData>
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={title}
            onSubmit={onSubmit}
            isLoading={isLoading}
            submitLabel={entity ? t('common.update') : t('common.create')}
        >
            <AsyncSelectField<NamedOption>
                name="employee_id"
                label={hrLeaveLabel('form_employee', 'Employee')}
                url="/api/employees"
                placeholder={hrLeaveLabel('form_employee', 'Employee')}
                labelFn={(item) => String(item.name ?? item.id)}
                initialLabel={entity?.employee?.name}
            />
            <AsyncSelectField<NamedOption>
                name="leave_type_id"
                label={hrLeaveLabel('form_leave_type', 'Leave type')}
                url="/api/leave-types"
                placeholder={hrLeaveLabel('form_leave_type', 'Leave type')}
                labelFn={(item) => String(item.name ?? item.id)}
                initialLabel={entity?.leave_type?.name}
            />
            <InputField
                name="year"
                label={hrLeaveLabel('form_year', 'Year')}
                inputMode="numeric"
            />
            <InputField
                name="entitled_days"
                label={hrLeaveLabel('form_entitled', 'Entitled days')}
                inputMode="decimal"
            />
            <InputField
                name="carried_over_days"
                label={hrLeaveLabel('form_carried', 'Carried over days')}
                inputMode="decimal"
            />
            <InputField
                name="used_days"
                label={hrLeaveLabel('form_used', 'Used days')}
                inputMode="decimal"
            />
            <InputField
                name="pending_days"
                label={hrLeaveLabel('form_pending', 'Pending days')}
                inputMode="decimal"
            />
        </EntityForm>
    );
}

export const EmployeeLeaveBalanceFormDialog =
    memo<EmployeeLeaveBalanceFormDialogProps>(
        function EmployeeLeaveBalanceFormDialog(props) {
            return (
                <EmployeeLeaveBalanceFormInner
                    key={
                        props.open ? (props.entity?.ulid ?? 'create') : 'closed'
                    }
                    {...props}
                />
            );
        },
    );
