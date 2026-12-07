'use client';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { DatePickerField } from '@/components/common/DatePickerField';
import { InputField } from '@/components/common/InputField';
import SelectField from '@/components/common/SelectField';
import { usePermissions } from '@/hooks/usePermissions';
import { ATTENDANCE_STATUS_OPTIONS, hrLabel } from './hr-attendance-helpers';

interface Props {
    branchInitialLabel?: string;
    shiftInitialLabel?: string;
}

/**
 * Cabang, tanggal, shift, jam masuk/pulang, dan status: dipakai bersama
 * `AttendanceFormDialog` dan `AttendanceBulkDialog`. User tanpa `view_all_branches`
 * tidak boleh memilih cabang lain (backend menjawab 403), jadi pilihan dikunci.
 */
export function AttendanceCommonFields({
    branchInitialLabel,
    shiftInitialLabel,
}: Readonly<Props>) {
    const { can } = usePermissions();

    return (
        <>
            <AsyncSelectField
                name="branch_id"
                url="/api/branches"
                label={hrLabel('column.branch', 'Branch')}
                initialLabel={branchInitialLabel}
                disabled={!can('view_all_branches')}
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
                initialLabel={shiftInitialLabel}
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
        </>
    );
}
