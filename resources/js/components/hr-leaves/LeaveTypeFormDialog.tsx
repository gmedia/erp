'use client';

import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import { SwitchField } from '@/components/common/SwitchField';
import { useTranslatableText } from '@/components/common/TranslatedText';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import { type LeaveType, type LeaveTypeFormData } from '@/types/hr-leave';
import { leaveTypeFormSchema } from '@/utils/schemas';
import { memo } from 'react';
import { hrLeaveLabel } from './hrLeaveColumns';

interface LeaveTypeFormDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: LeaveType | null;
    onSubmit: (data: LeaveTypeFormData) => void;
    isLoading?: boolean;
}

const emptyForm = (): LeaveTypeFormData => ({
    code: '',
    name: '',
    default_days_per_year: '0',
    is_paid: true,
    requires_attachment: false,
    carry_over_max_days: '0',
    is_active: true,
});

const getLeaveTypeFormDefaults = (
    entity?: LeaveType | null,
): LeaveTypeFormData => {
    if (!entity) {
        return emptyForm();
    }

    return {
        code: entity.code,
        name: entity.name,
        default_days_per_year: entity.default_days_per_year,
        is_paid: entity.is_paid,
        requires_attachment: entity.requires_attachment,
        carry_over_max_days: entity.carry_over_max_days,
        is_active: entity.is_active,
    };
};

function LeaveTypeFormInner({
    open,
    onOpenChange,
    entity,
    onSubmit,
    isLoading = false,
}: Readonly<LeaveTypeFormDialogProps>) {
    const { t } = useTranslation();
    const form = useEntityForm<LeaveTypeFormData, LeaveType>({
        schema: leaveTypeFormSchema,
        getDefaults: getLeaveTypeFormDefaults,
        entity,
    });
    const title = useTranslatableText(
        entity
            ? hrLeaveLabel('edit_type', 'Edit Leave Type')
            : hrLeaveLabel('add_type', 'Add Leave Type'),
    );

    return (
        <EntityForm<LeaveTypeFormData>
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={title}
            onSubmit={onSubmit}
            isLoading={isLoading}
            submitLabel={entity ? t('common.update') : t('common.create')}
        >
            <InputField name="code" label={hrLeaveLabel('form_code', 'Code')} />
            <InputField name="name" label={hrLeaveLabel('form_name', 'Name')} />
            <InputField
                name="default_days_per_year"
                label={hrLeaveLabel('form_annual_quota', 'Annual quota (days)')}
                inputMode="decimal"
            />
            <InputField
                name="carry_over_max_days"
                label={hrLeaveLabel(
                    'form_carry_over_max',
                    'Max carry-over (days)',
                )}
                inputMode="decimal"
            />
            <SwitchField
                name="is_paid"
                label={hrLeaveLabel('form_paid', 'Paid leave')}
            />
            <SwitchField
                name="requires_attachment"
                label={hrLeaveLabel(
                    'form_requires_attachment',
                    'Requires attachment',
                )}
            />
            <SwitchField
                name="is_active"
                label={hrLeaveLabel('form_is_active', 'Active')}
            />
        </EntityForm>
    );
}

export const LeaveTypeFormDialog = memo<LeaveTypeFormDialogProps>(
    function LeaveTypeFormDialog(props) {
        return (
            <LeaveTypeFormInner
                key={props.open ? (props.entity?.ulid ?? 'create') : 'closed'}
                {...props}
            />
        );
    },
);
