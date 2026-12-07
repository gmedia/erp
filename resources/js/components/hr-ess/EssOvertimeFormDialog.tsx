'use client';

import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import SelectField from '@/components/common/SelectField';
import { SwitchField } from '@/components/common/SwitchField';
import { TextareaField } from '@/components/common/TextareaField';
import { type HrLeaveFormProps } from '@/components/hr-leaves/HrLeaveTabPanel';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import {
    type EssOvertimeFormData,
    type EssOvertimeRequest,
} from '@/types/hr-ess';
import { memo } from 'react';
import { essFormLabel } from './essLabels';
import { essOvertimeFormSchema } from './essSchemas';

/** Tipe hari lembur sesuai `OvertimeRateConfig::DAY_TYPES` (PP 35/2021). */
const DAY_TYPE_OPTIONS = [
    {
        value: 'workday',
        label: { key: 'page.hr_ess.day_type_workday', fallback: 'Workday' },
    },
    {
        value: 'weekend_5day',
        label: {
            key: 'page.hr_ess.day_type_weekend_5day',
            fallback: 'Weekend (5-day week)',
        },
    },
    {
        value: 'weekend_6day',
        label: {
            key: 'page.hr_ess.day_type_weekend_6day',
            fallback: 'Weekend (6-day week)',
        },
    },
    {
        value: 'holiday',
        label: {
            key: 'page.hr_ess.day_type_holiday',
            fallback: 'Public holiday',
        },
    },
];

const emptyForm = (): EssOvertimeFormData => ({
    overtime_date: '',
    start_time: '',
    end_time: '',
    is_overnight: false,
    day_type: 'workday',
    reason: '',
});

function EssOvertimeFormInner({
    open,
    onOpenChange,
    onSubmit,
    isLoading = false,
}: Readonly<HrLeaveFormProps<EssOvertimeRequest, EssOvertimeFormData>>) {
    const { t } = useTranslation();
    const form = useEntityForm<EssOvertimeFormData, EssOvertimeRequest>({
        schema: essOvertimeFormSchema,
        getDefaults: emptyForm,
        entity: null,
    });

    return (
        <EntityForm<EssOvertimeFormData>
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={t('page.hr_ess.overtime_form_title')}
            onSubmit={onSubmit}
            isLoading={isLoading}
            submitLabel={t('page.hr_ess.overtime_form_submit')}
        >
            <DatePickerField
                name="overtime_date"
                label={essFormLabel('overtime_date', 'Overtime date')}
            />
            <div className="grid grid-cols-2 gap-3">
                <InputField
                    name="start_time"
                    type="time"
                    label={essFormLabel('start_time', 'Start time')}
                />
                <InputField
                    name="end_time"
                    type="time"
                    label={essFormLabel('end_time', 'End time')}
                />
            </div>
            <SwitchField
                name="is_overnight"
                label={essFormLabel('is_overnight', 'Ends after midnight')}
            />
            <SelectField
                name="day_type"
                label={essFormLabel('day_type', 'Day type')}
                options={DAY_TYPE_OPTIONS}
            />
            <TextareaField
                name="reason"
                label={essFormLabel('reason', 'Reason')}
            />
        </EntityForm>
    );
}

/** Dialog ajukan lembur ESS; `key` mereset form setiap dialog dibuka. */
export const EssOvertimeFormDialog = memo<
    HrLeaveFormProps<EssOvertimeRequest, EssOvertimeFormData>
>(function EssOvertimeFormDialog(props) {
    return (
        <EssOvertimeFormInner key={props.open ? 'open' : 'closed'} {...props} />
    );
});
