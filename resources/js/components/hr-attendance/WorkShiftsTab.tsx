'use client';

import { CrudTabPanel } from '@/components/common/CrudTabPanel';
import { useTranslation } from '@/contexts/i18n-context';
import {
    type WorkShiftItem,
    type WorkShiftPayload,
} from '@/types/hr-attendance';
import { workShiftColumns } from './HrAttendanceColumns';
import { WorkShiftFormDialog } from './WorkShiftFormDialog';
import {
    SHIFT_ENDPOINT,
    SHIFT_QUERY_KEY,
    hrLabel,
} from './hr-attendance-helpers';

export function WorkShiftsTab() {
    const { t } = useTranslation();

    return (
        <CrudTabPanel<WorkShiftItem, WorkShiftPayload>
            columns={workShiftColumns}
            apiEndpoint={SHIFT_ENDPOINT}
            queryKey={SHIFT_QUERY_KEY}
            entityName="Work Shift"
            toastEntityName={t('page.hr_attendance.shift.entity_name')}
            permissionPrefix="hr_attendance"
            searchPlaceholder={hrLabel(
                'shift.search_placeholder',
                'Search shift code or name...',
            )}
            FormComponent={WorkShiftFormDialog}
            getDeleteMessage={(item) =>
                t('page.hr_attendance.shift.delete_message', {
                    name: item.name,
                })
            }
        />
    );
}
