'use client';

import { CrudTabPanel } from '@/components/common/CrudTabPanel';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import {
    type PublicHolidayItem,
    type PublicHolidayPayload,
} from '@/types/hr-attendance';
import { useMemo } from 'react';
import { buildPublicHolidayColumns } from './HrAttendanceColumns';
import { PublicHolidayFormDialog } from './PublicHolidayFormDialog';
import {
    HOLIDAY_ENDPOINT,
    HOLIDAY_QUERY_KEY,
    hrLabel,
} from './hr-attendance-helpers';

export function PublicHolidaysTab() {
    const { t } = useTranslation();
    const { can } = usePermissions();
    const canManageNational = can('view_all_branches');
    const columns = useMemo(
        () => buildPublicHolidayColumns(canManageNational),
        [canManageNational],
    );

    return (
        <CrudTabPanel<PublicHolidayItem, PublicHolidayPayload>
            columns={columns}
            apiEndpoint={HOLIDAY_ENDPOINT}
            queryKey={HOLIDAY_QUERY_KEY}
            entityName="Public Holiday"
            toastEntityName={t('page.hr_attendance.holiday.entity_name')}
            permissionPrefix="hr_attendance"
            searchPlaceholder={hrLabel(
                'holiday.search_placeholder',
                'Search holiday name...',
            )}
            FormComponent={PublicHolidayFormDialog}
            getDeleteMessage={(item) =>
                t('page.hr_attendance.holiday.delete_message', {
                    name: item.name,
                })
            }
        />
    );
}
