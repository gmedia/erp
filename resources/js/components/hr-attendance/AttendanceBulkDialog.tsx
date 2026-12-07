'use client';

import EntityForm from '@/components/common/EntityForm';
import { useFormOpenCycleKey } from '@/components/tax/useTaxFormText';
import { useAuth } from '@/contexts/auth-context';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import axiosInstance from '@/lib/axios';
import { handleApiError } from '@/utils/errorHandling';
import { useQueryClient } from '@tanstack/react-query';
import { memo, useState } from 'react';
import { toast } from 'sonner';
import { AttendanceCommonFields } from './AttendanceCommonFields';
import { clockPayload } from './hr-attendance-clock';
import {
    ATTENDANCE_ENDPOINT,
    ATTENDANCE_QUERY_KEY,
    ATTENDANCE_SUMMARY_QUERY_KEY,
    fetchBranchEmployeeIds,
} from './hr-attendance-helpers';
import {
    attendanceBulkSchema,
    type AttendanceBulkFormData,
} from './hr-attendance-schemas';

interface Props {
    open: boolean;
    onOpenChange: (open: boolean) => void;
}

/** Batas `records` per request di `BulkAttendanceRecordRequest` (max:500). */
const BULK_CHUNK_SIZE = 500;

const getDefaults = (ownBranchId: number | null): AttendanceBulkFormData => ({
    branch_id: ownBranchId ? String(ownBranchId) : '',
    work_shift_id: '',
    attendance_date: '',
    status: 'present',
    clock_in: '08:00',
    clock_out: '17:00',
});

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
            const employeeIds = await fetchBranchEmployeeIds(values.branch_id);
            const records = employeeIds.map((employeeId) => ({
                employee_id: employeeId,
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

            for (let i = 0; i < records.length; i += BULK_CHUNK_SIZE) {
                await axiosInstance.post(`${ATTENDANCE_ENDPOINT}/bulk`, {
                    records: records.slice(i, i + BULK_CHUNK_SIZE),
                });
            }
            await queryClient.invalidateQueries({
                queryKey: ATTENDANCE_QUERY_KEY,
            });
            await queryClient.invalidateQueries({
                queryKey: ATTENDANCE_SUMMARY_QUERY_KEY,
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
            <AttendanceCommonFields />
        </EntityForm>
    );
}

export const AttendanceBulkDialog = memo<Props>(
    function AttendanceBulkDialog(props) {
        const key = useFormOpenCycleKey(props.open, 'bulk');
        return <AttendanceBulkInner key={key} {...props} />;
    },
);
