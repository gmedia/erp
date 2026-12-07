'use client';

import { type CrudTabFormProps } from '@/components/common/CrudTabPanel';
import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import NameField from '@/components/common/NameField';
import { SwitchField } from '@/components/common/SwitchField';
import { useFormOpenCycleKey } from '@/components/tax/useTaxFormText';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import {
    type WorkShiftItem,
    type WorkShiftPayload,
} from '@/types/hr-attendance';
import { memo } from 'react';
import { hrLabel } from './hr-attendance-helpers';
import {
    workShiftFormSchema,
    type WorkShiftFormData,
} from './hr-attendance-schemas';

type Props = CrudTabFormProps<WorkShiftItem, WorkShiftPayload>;

const getDefaults = (entity?: WorkShiftItem | null): WorkShiftFormData => ({
    code: entity?.code ?? '',
    name: entity?.name ?? '',
    start_time: entity?.start_time ?? '08:00',
    end_time: entity?.end_time ?? '17:00',
    break_minutes: String(entity?.break_minutes ?? 60),
    late_grace_minutes: String(entity?.late_grace_minutes ?? 15),
    early_leave_grace_minutes: String(entity?.early_leave_grace_minutes ?? 15),
    is_active: entity?.is_active ?? true,
});

function WorkShiftFormInner({
    open,
    onOpenChange,
    entity,
    onSubmit,
    isLoading = false,
}: Readonly<Props>) {
    const { t } = useTranslation();
    const isEdit = Boolean(entity);
    const form = useEntityForm<WorkShiftFormData, WorkShiftItem>({
        schema: workShiftFormSchema,
        getDefaults,
        entity,
    });
    const handleSave = (values: WorkShiftFormData) => {
        // `is_overnight` diturunkan backend dari urutan jam masuk dan pulang.
        onSubmit({
            code: values.code,
            name: values.name,
            start_time: values.start_time,
            end_time: values.end_time,
            break_minutes: Number(values.break_minutes),
            late_grace_minutes: Number(values.late_grace_minutes),
            early_leave_grace_minutes: Number(values.early_leave_grace_minutes),
            is_active: values.is_active,
        });
    };

    return (
        <EntityForm
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={t(
                isEdit
                    ? 'page.hr_attendance.shift.edit_title'
                    : 'page.hr_attendance.shift.add_title',
            )}
            onSubmit={handleSave}
            submitLabel={isEdit ? t('common.update') : t('common.add')}
            isLoading={isLoading}
        >
            <InputField name="code" label={hrLabel('column.code', 'Code')} />
            <NameField name="name" label={hrLabel('column.name', 'Name')} />
            <div className="grid gap-4 sm:grid-cols-2">
                <InputField
                    name="start_time"
                    type="time"
                    label={hrLabel('shift.start_time', 'Start time')}
                />
                <InputField
                    name="end_time"
                    type="time"
                    label={hrLabel('shift.end_time', 'End time')}
                />
            </div>
            <div className="grid gap-4 sm:grid-cols-3">
                <InputField
                    name="break_minutes"
                    inputMode="numeric"
                    label={hrLabel('shift.break_minutes', 'Break (min)')}
                />
                <InputField
                    name="late_grace_minutes"
                    inputMode="numeric"
                    label={hrLabel('column.late_grace', 'Late tolerance (min)')}
                />
                <InputField
                    name="early_leave_grace_minutes"
                    inputMode="numeric"
                    label={hrLabel(
                        'shift.early_grace',
                        'Early leave tolerance (min)',
                    )}
                />
            </div>
            <SwitchField
                name="is_active"
                label={hrLabel('shift.is_active', 'Active')}
            />
        </EntityForm>
    );
}

export const WorkShiftFormDialog = memo<Props>(
    function WorkShiftFormDialog(props) {
        const key = useFormOpenCycleKey(
            props.open,
            props.entity?.ulid ?? 'create',
        );
        return <WorkShiftFormInner key={key} {...props} />;
    },
);
