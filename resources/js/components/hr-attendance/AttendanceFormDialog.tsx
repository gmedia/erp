'use client';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { type CrudTabFormProps } from '@/components/common/CrudTabPanel';
import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import SelectField from '@/components/common/SelectField';
import { TextareaField } from '@/components/common/TextareaField';
import { useFormOpenCycleKey } from '@/components/tax/useTaxFormText';
import { useAuth } from '@/contexts/auth-context';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import {
    type AttendancePayload,
    type AttendanceRecordItem,
} from '@/types/hr-attendance';
import { toDateInputValue } from '@/utils/date-format';
import { memo } from 'react';
import {
    ATTENDANCE_STATUS_OPTIONS,
    clockPayload,
    hrLabel,
    isoClockTime,
} from './hr-attendance-helpers';
import {
    attendanceFormSchema,
    type AttendanceFormData,
} from './hr-attendance-schemas';

type Props = CrudTabFormProps<AttendanceRecordItem, AttendancePayload>;

const timeOrEmpty = (value: string | null | undefined) => {
    const time = isoClockTime(value);
    return time === '-' ? '' : time;
};

const getDefaults = (
    entity?: AttendanceRecordItem | null,
    ownBranchId?: number | null,
): AttendanceFormData => ({
    employee_id: entity ? String(entity.employee_id) : '',
    branch_id: entity
        ? String(entity.branch_id)
        : ownBranchId
          ? String(ownBranchId)
          : '',
    work_shift_id: entity?.work_shift_id ? String(entity.work_shift_id) : '',
    attendance_date: toDateInputValue(entity?.attendance_date),
    status: entity?.status ?? 'present',
    clock_in: timeOrEmpty(entity?.clock_in_at),
    clock_out: timeOrEmpty(entity?.clock_out_at),
    notes: entity?.notes ?? '',
});

function AttendanceFormInner({
    open,
    onOpenChange,
    entity,
    onSubmit,
    isLoading = false,
}: Readonly<Props>) {
    const { t } = useTranslation();
    const { employee } = useAuth();
    const ownBranchId =
        employee?.current_employment?.branch_id ?? employee?.branch_id ?? null;
    const isEdit = Boolean(entity);
    const form = useEntityForm<AttendanceFormData, AttendanceRecordItem>({
        schema: attendanceFormSchema,
        getDefaults: (item) => getDefaults(item, ownBranchId),
        entity,
    });
    const handleSave = (values: AttendanceFormData) => {
        onSubmit({
            employee_id: Number(values.employee_id),
            branch_id: Number(values.branch_id),
            work_shift_id: values.work_shift_id
                ? Number(values.work_shift_id)
                : null,
            attendance_date: values.attendance_date,
            status: values.status,
            ...clockPayload(values),
            notes: values.notes || null,
        });
    };

    return (
        <EntityForm
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={t(
                isEdit
                    ? 'page.hr_attendance.form.edit_title'
                    : 'page.hr_attendance.form.add_title',
            )}
            onSubmit={handleSave}
            submitLabel={isEdit ? t('common.update') : t('common.add')}
            isLoading={isLoading}
            className="sm:max-w-[640px]"
        >
            <AsyncSelectField
                name="employee_id"
                url="/api/employees"
                label={hrLabel('column.employee', 'Employee')}
                initialLabel={entity?.employee_name ?? undefined}
            />
            <AsyncSelectField
                name="branch_id"
                url="/api/branches"
                label={hrLabel('column.branch', 'Branch')}
                initialLabel={entity?.branch_name ?? undefined}
            />
            <DatePickerField
                name="attendance_date"
                label={hrLabel('column.date', 'Date')}
            />
            <AsyncSelectField
                name="work_shift_id"
                url="/api/work-shifts"
                label={hrLabel('column.shift', 'Shift')}
                labelFn={(item: { code?: string; name?: string }) =>
                    `${item.code ?? ''} - ${item.name ?? ''}`
                }
                initialLabel={entity?.work_shift_name ?? undefined}
            />
            <div className="grid gap-4 sm:grid-cols-2">
                <InputField
                    name="clock_in"
                    type="time"
                    label={hrLabel('form.clock_in', 'Clock in')}
                />
                <InputField
                    name="clock_out"
                    type="time"
                    label={hrLabel('form.clock_out', 'Clock out')}
                />
            </div>
            <SelectField
                name="status"
                label={hrLabel('column.status', 'Status')}
                options={ATTENDANCE_STATUS_OPTIONS}
            />
            <TextareaField
                name="notes"
                label={hrLabel('form.notes', 'Notes')}
                rows={2}
            />
        </EntityForm>
    );
}

/** Dipasang ulang tiap siklus buka/ganti entity agar form dan AsyncSelect mulai bersih. */
export const AttendanceFormDialog = memo<Props>(
    function AttendanceFormDialog(props) {
        const key = useFormOpenCycleKey(
            props.open,
            props.entity?.ulid ?? 'create',
        );
        return <AttendanceFormInner key={key} {...props} />;
    },
);
