'use client';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import SelectField from '@/components/common/SelectField';
import { SwitchField } from '@/components/common/SwitchField';
import { TextareaField } from '@/components/common/TextareaField';
import { useAuth } from '@/contexts/auth-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import { usePermissions } from '@/hooks/usePermissions';
import axiosInstance from '@/lib/axios';
import { toDateInputValue } from '@/utils/date-format';
import { useMemo } from 'react';
import {
    OVERTIME_DAY_TYPE_OPTIONS,
    type OvertimeRequestItem,
} from './hr-overtime-helpers';
import {
    createOvertimeRequestFormSchema,
    type OvertimeRequestFormData,
} from './hr-overtime-schemas';
import { useOvertimeFormDialog } from './useOvertimeFormDialog';
import {
    OVERTIME_API_ENDPOINT,
    OVERTIME_QUERY_KEY,
} from './useOvertimeWorkflow';

interface OvertimeRequestFormDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** null = tambah, nilai = ubah draft. */
    entity: OvertimeRequestItem | null;
}

const getDefaults = (
    entity?: OvertimeRequestItem | null,
): OvertimeRequestFormData => ({
    employee_id: entity ? String(entity.employee_id) : '',
    branch_id: entity ? String(entity.branch_id) : '',
    overtime_date: toDateInputValue(entity?.overtime_date),
    start_time: entity ? entity.start_time.slice(0, 5) : '',
    end_time: entity ? entity.end_time.slice(0, 5) : '',
    is_overnight: entity?.is_overnight ?? false,
    day_type: entity?.day_type ?? 'workday',
    reason: entity?.reason ?? '',
});

export function OvertimeRequestFormDialog({
    open,
    onOpenChange,
    entity,
}: Readonly<OvertimeRequestFormDialogProps>) {
    const { can } = usePermissions();
    const { employee } = useAuth();
    const canPickGlobal = can('view_all_branches');
    const ownBranchId =
        employee?.current_employment?.branch_id ?? employee?.branch_id ?? null;
    const lockedBranchId =
        !canPickGlobal && ownBranchId !== null ? String(ownBranchId) : null;
    const showBranchField = lockedBranchId === null;

    const schema = useMemo(
        () => createOvertimeRequestFormSchema(showBranchField),
        [showBranchField],
    );

    const form = useEntityForm<OvertimeRequestFormData, OvertimeRequestItem>({
        schema,
        getDefaults,
        entity,
    });

    const { isEdit, save, shellProps } = useOvertimeFormDialog({
        open,
        onOpenChange,
        entity,
        form,
        getDefaults,
        queryKey: OVERTIME_QUERY_KEY,
        saveFailedKey: 'page.hr_overtime.save_failed',
        addTitleKey: 'page.hr_overtime.form.add_title',
        editTitleKey: 'page.hr_overtime.form.edit_title',
    });

    const handleSave = (values: OvertimeRequestFormData) => {
        const schedule = {
            overtime_date: values.overtime_date,
            start_time: values.start_time,
            end_time: values.end_time,
            is_overnight: values.is_overnight,
            day_type: values.day_type,
            reason: values.reason,
        };

        return save(() =>
            isEdit && entity
                ? // Karyawan & cabang tidak dapat diubah lewat PUT (hanya jadwal).
                  axiosInstance.put(
                      `${OVERTIME_API_ENDPOINT}/${entity.ulid}`,
                      schedule,
                  )
                : axiosInstance.post(OVERTIME_API_ENDPOINT, {
                      employee_id: Number(values.employee_id),
                      branch_id: lockedBranchId
                          ? Number(lockedBranchId)
                          : Number(values.branch_id),
                      ...schedule,
                  }),
        );
    };

    return (
        <EntityForm form={form} onSubmit={handleSave} {...shellProps}>
            {showBranchField ? (
                <AsyncSelectField
                    name="branch_id"
                    url="/api/branches"
                    disabled={isEdit}
                    initialLabel={entity?.branch?.name}
                    label={{
                        key: 'page.hr_overtime.column.branch',
                        fallback: 'Branch',
                    }}
                />
            ) : null}
            <AsyncSelectField
                name="employee_id"
                url="/api/employees"
                disabled={isEdit}
                initialLabel={entity?.employee?.name}
                label={{
                    key: 'page.hr_overtime.column.employee',
                    fallback: 'Employee',
                }}
            />
            <DatePickerField
                name="overtime_date"
                label={{
                    key: 'page.hr_overtime.column.overtime_date',
                    fallback: 'Date',
                }}
            />
            <div className="grid gap-4 sm:grid-cols-2">
                <InputField
                    name="start_time"
                    type="time"
                    label={{
                        key: 'page.hr_overtime.form.start_time',
                        fallback: 'Start time',
                    }}
                />
                <InputField
                    name="end_time"
                    type="time"
                    label={{
                        key: 'page.hr_overtime.form.end_time',
                        fallback: 'End time',
                    }}
                />
            </div>
            <SwitchField
                name="is_overnight"
                label={{
                    key: 'page.hr_overtime.form.is_overnight',
                    fallback: 'Crosses midnight',
                }}
            />
            <SelectField
                name="day_type"
                label={{
                    key: 'page.hr_overtime.column.day_type',
                    fallback: 'Day Type',
                }}
                options={[...OVERTIME_DAY_TYPE_OPTIONS]}
            />
            <TextareaField
                name="reason"
                label={{
                    key: 'page.hr_overtime.form.reason',
                    fallback: 'Reason',
                }}
            />
        </EntityForm>
    );
}
