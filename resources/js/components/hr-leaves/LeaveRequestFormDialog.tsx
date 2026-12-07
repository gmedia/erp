'use client';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { ChunkedFileInput } from '@/components/common/ChunkedFileInput';
import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { SwitchField } from '@/components/common/SwitchField';
import { TextareaField } from '@/components/common/TextareaField';
import { useTranslatableText } from '@/components/common/TranslatedText';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import { type LeaveRequest, type LeaveRequestFormData } from '@/types/hr-leave';
import { leaveRequestFormSchema } from '@/utils/schemas';
import { memo } from 'react';
import { useFormContext } from 'react-hook-form';
import { hrLeaveLabel } from './hrLeaveColumns';

type NamedOption = { id: number } & Record<string, string | number>;

interface LeaveRequestFormDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: LeaveRequest | null;
    onSubmit: (data: LeaveRequestFormData) => void;
    isLoading?: boolean;
}

const emptyForm = (): LeaveRequestFormData => ({
    employee_id: '',
    leave_type_id: '',
    start_date: '',
    end_date: '',
    is_half_day: false,
    reason: '',
    attachment_upload_id: '',
});

const getLeaveRequestFormDefaults = (
    entity?: LeaveRequest | null,
): LeaveRequestFormData => {
    if (!entity) {
        return emptyForm();
    }

    return {
        ...emptyForm(),
        employee_id: String(entity.employee_id),
        leave_type_id: String(entity.leave_type_id),
        start_date: entity.start_date,
        end_date: entity.end_date,
        is_half_day: entity.is_half_day,
        reason: entity.reason ?? '',
    };
};

function LeaveAttachmentField() {
    const { setValue } = useFormContext<LeaveRequestFormData>();
    const hint = useTranslatableText(
        hrLeaveLabel(
            'form_attachment_hint',
            'PDF, JPG, or PNG. Upload before saving.',
        ),
    );

    return (
        <ChunkedFileInput
            id="attachment"
            purpose="leave_attachment"
            onChange={(result) =>
                setValue('attachment_upload_id', result?.uploadId ?? '', {
                    shouldDirty: true,
                })
            }
            accept="application/pdf,image/jpeg,image/png"
            hint={hint}
        />
    );
}

function LeaveRequestFormFields() {
    return (
        <>
            <AsyncSelectField<NamedOption>
                name="employee_id"
                label={hrLeaveLabel('form_employee', 'Employee')}
                url="/api/employees"
                placeholder={hrLeaveLabel('form_employee', 'Employee')}
                labelFn={(item) => String(item.name ?? item.id)}
            />
            <AsyncSelectField<NamedOption>
                name="leave_type_id"
                label={hrLeaveLabel('form_leave_type', 'Leave type')}
                url="/api/leave-types"
                placeholder={hrLeaveLabel('form_leave_type', 'Leave type')}
                labelFn={(item) => String(item.name ?? item.id)}
            />
            <DatePickerField
                name="start_date"
                label={hrLeaveLabel('form_start_date', 'Start date')}
            />
            <DatePickerField
                name="end_date"
                label={hrLeaveLabel('form_end_date', 'End date')}
            />
            <SwitchField
                name="is_half_day"
                label={hrLeaveLabel('form_half_day', 'Half day')}
            />
            <TextareaField
                name="reason"
                label={hrLeaveLabel('form_reason', 'Reason')}
            />
            <LeaveAttachmentField />
        </>
    );
}

function LeaveRequestFormInner({
    open,
    onOpenChange,
    entity,
    onSubmit,
    isLoading = false,
}: Readonly<LeaveRequestFormDialogProps>) {
    const { t } = useTranslation();
    const form = useEntityForm<LeaveRequestFormData, LeaveRequest>({
        schema: leaveRequestFormSchema,
        getDefaults: getLeaveRequestFormDefaults,
        entity,
    });
    const title = useTranslatableText(
        entity
            ? hrLeaveLabel('edit_request', 'Edit Leave Request')
            : hrLeaveLabel('add_request', 'Add Leave Request'),
    );

    return (
        <EntityForm<LeaveRequestFormData>
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={title}
            onSubmit={onSubmit}
            isLoading={isLoading}
            submitLabel={entity ? t('common.update') : t('common.create')}
        >
            <LeaveRequestFormFields />
        </EntityForm>
    );
}

export const LeaveRequestFormDialog = memo<LeaveRequestFormDialogProps>(
    function LeaveRequestFormDialog(props) {
        return (
            <LeaveRequestFormInner
                key={props.entity?.ulid ?? 'create'}
                {...props}
            />
        );
    },
);
