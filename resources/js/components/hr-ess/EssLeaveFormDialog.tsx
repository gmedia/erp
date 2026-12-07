'use client';

import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import SelectField from '@/components/common/SelectField';
import { SwitchField } from '@/components/common/SwitchField';
import { TextareaField } from '@/components/common/TextareaField';
import { type HrLeaveFormProps } from '@/components/hr-leaves/HrLeaveTabPanel';
import { LeaveAttachmentField } from '@/components/hr-leaves/LeaveRequestFormDialog';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import { type EssLeaveFormData } from '@/types/hr-ess';
import { type LeaveRequest } from '@/types/hr-leave';
import { memo } from 'react';
import { essFormLabel } from './essLabels';
import { essLeaveFormSchema } from './essSchemas';
import { useEssLeaveBalances } from './useEssLeaveBalances';

const emptyForm = (): EssLeaveFormData => ({
    leave_type_id: '',
    start_date: '',
    end_date: '',
    is_half_day: false,
    reason: '',
    attachment_upload_id: '',
});

function EssLeaveFormFields() {
    const { data: balances } = useEssLeaveBalances();
    const options = (balances ?? [])
        .filter((balance) => balance.leave_type !== null)
        .map((balance) => ({
            value: String(balance.leave_type_id),
            label: balance.leave_type?.name ?? '-',
        }));

    return (
        <>
            <SelectField
                name="leave_type_id"
                label={essFormLabel('leave_type', 'Leave type')}
                placeholder={essFormLabel(
                    'leave_type_placeholder',
                    'Select leave type',
                )}
                options={options}
            />
            <DatePickerField
                name="start_date"
                label={essFormLabel('start_date', 'Start date')}
            />
            <DatePickerField
                name="end_date"
                label={essFormLabel('end_date', 'End date')}
            />
            <SwitchField
                name="is_half_day"
                label={essFormLabel('half_day', 'Half day')}
            />
            <TextareaField
                name="reason"
                label={essFormLabel('reason', 'Reason')}
            />
            <LeaveAttachmentField />
        </>
    );
}

function EssLeaveFormInner({
    open,
    onOpenChange,
    onSubmit,
    isLoading = false,
}: Readonly<HrLeaveFormProps<LeaveRequest, EssLeaveFormData>>) {
    const { t } = useTranslation();
    const form = useEntityForm<EssLeaveFormData, LeaveRequest>({
        schema: essLeaveFormSchema,
        getDefaults: emptyForm,
        entity: null,
    });

    return (
        <EntityForm<EssLeaveFormData>
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={t('page.hr_ess.leave_form_title')}
            onSubmit={onSubmit}
            isLoading={isLoading}
            submitLabel={t('page.hr_ess.leave_form_submit')}
        >
            <EssLeaveFormFields />
        </EntityForm>
    );
}

/** Dialog ajukan cuti ESS; `key` mereset form setiap dialog dibuka. */
export const EssLeaveFormDialog = memo<
    HrLeaveFormProps<LeaveRequest, EssLeaveFormData>
>(function EssLeaveFormDialog(props) {
    return (
        <EssLeaveFormInner key={props.open ? 'open' : 'closed'} {...props} />
    );
});
