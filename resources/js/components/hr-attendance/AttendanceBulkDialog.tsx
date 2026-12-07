'use client';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import SelectField from '@/components/common/SelectField';
import { useFormOpenCycleKey } from '@/components/tax/useTaxFormText';
import { useAuth } from '@/contexts/auth-context';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import axiosInstance from '@/lib/axios';
import { handleApiError } from '@/utils/errorHandling';
import { useQueryClient } from '@tanstack/react-query';
import { memo, useState } from 'react';
import { toast } from 'sonner';
import {
    ATTENDANCE_ENDPOINT,
    ATTENDANCE_QUERY_KEY,
    ATTENDANCE_STATUS_OPTIONS,
    clockPayload,
    hrLabel,
} from './hr-attendance-helpers';
import {
    attendanceBulkSchema,
    type AttendanceBulkFormData,
} from './hr-attendance-schemas';

interface Props {
    open: boolean;
    onOpenChange: (open: boolean) => void;
}

const getDefaults = (ownBranchId: number | null): AttendanceBulkFormData => ({
    branch_id: ownBranchId ? String(ownBranchId) : '',
    work_shift_id: '',
    attendance_date: '',
    status: 'present',
    clock_in: '08:00',
    clock_out: '17:00',
});

interface EmployeeRow {
    id: number;
}

/** Input massal: satu status/jam untuk seluruh karyawan di cabang terpilih pada satu tanggal. */
function AttendanceBulkInner({ open, onOpenChange }: Readonly<Props>) {
    const { t } = useTranslation();
    const { employee } = useAuth();
    const queryClient = useQueryClient();
    const [saving, setSaving] = useState(false);
    const ownBranchId =
        employee?.current_employment?.branch_id ?? employee?.branch_id ?? null;
    const form = useEntityForm<AttendanceBulkFormData>({
        schema: attendanceBulkSchema,
        getDefaults: () => getDefaults(ownBranchId),
    });

    const handleSave = async (values: AttendanceBulkFormData) => {
        setSaving(true);
        try {
            const { data } = await axiosInstance.get<{ data: EmployeeRow[] }>(
                '/api/employees',
                { params: { branch_id: values.branch_id, per_page: 100 } },
            );
            const records = data.data.map((row) => ({
                employee_id: row.id,
                branch_id: Number(values.branch_id),
                work_shift_id: values.work_shift_id
                    ? Number(values.work_shift_id)
                    : null,
                attendance_date: values.attendance_date,
                status: values.status,
                ...clockPayload(values),
                source: 'manual',
            }));

            if (records.length === 0) {
                toast.error(t('page.hr_attendance.bulk.no_employees'));
                return;
            }

            await axiosInstance.post(`${ATTENDANCE_ENDPOINT}/bulk`, {
                records,
            });
            await queryClient.invalidateQueries({
                queryKey: ATTENDANCE_QUERY_KEY,
            });
            toast.success(
                t('page.hr_attendance.bulk.saved', {
                    count: String(records.length),
                }),
            );
            onOpenChange(false);
        } catch (error: unknown) {
            handleApiError(error, t('page.hr_attendance.save_failed'));
        } finally {
            setSaving(false);
        }
    };

    return (
        <EntityForm
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={t('page.hr_attendance.bulk.title')}
            onSubmit={handleSave}
            submitLabel={t('page.hr_attendance.bulk.submit')}
            isLoading={saving}
            className="sm:max-w-[560px]"
        >
            <AsyncSelectField
                name="branch_id"
                url="/api/branches"
                label={hrLabel('column.branch', 'Branch')}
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
        </EntityForm>
    );
}

export const AttendanceBulkDialog = memo<Props>(
    function AttendanceBulkDialog(props) {
        const key = useFormOpenCycleKey(props.open, 'bulk');
        return <AttendanceBulkInner key={key} {...props} />;
    },
);
