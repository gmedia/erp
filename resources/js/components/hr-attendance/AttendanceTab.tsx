'use client';

import { CrudTabPanel } from '@/components/common/CrudTabPanel';
import {
    createBranchFilterField,
    createDateRangeFilterFields,
    createEmployeeLookupFilterField,
    createSelectFilterField,
    createTextFilterField,
    type FieldDescriptor,
} from '@/components/common/filters';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import {
    type AttendancePayload,
    type AttendanceRecordItem,
} from '@/types/hr-attendance';
import { useQueryClient } from '@tanstack/react-query';
import { ListPlus } from 'lucide-react';
import { useCallback, useMemo, useState } from 'react';
import { AttendanceBulkDialog } from './AttendanceBulkDialog';
import { AttendanceFormDialog } from './AttendanceFormDialog';
import { AttendanceSummaryCards } from './AttendanceSummaryCards';
import { attendanceColumns } from './HrAttendanceColumns';
import {
    ATTENDANCE_ENDPOINT,
    ATTENDANCE_QUERY_KEY,
    ATTENDANCE_STATUS_OPTIONS,
    ATTENDANCE_SUMMARY_QUERY_KEY,
    hrLabel,
    recentMonthOptions,
} from './hr-attendance-helpers';

function currentMonth(): string {
    const now = new Date();
    return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}`;
}

function createFilterFields(locale: string): FieldDescriptor[] {
    return [
        createTextFilterField(
            'search',
            { key: 'column.search', fallback: 'Search' },
            hrLabel('search_placeholder', 'Search employee name or code...'),
        ),
        createSelectFilterField(
            'month',
            hrLabel('filter.month', 'Month'),
            recentMonthOptions(locale),
            hrLabel('filter.all_months', 'All months'),
        ),
        createSelectFilterField(
            'status',
            hrLabel('column.status', 'Status'),
            ATTENDANCE_STATUS_OPTIONS,
            hrLabel('filter.all_statuses', 'All statuses'),
        ),
        createBranchFilterField(),
        createEmployeeLookupFilterField(),
        ...createDateRangeFilterFields(
            hrLabel('filter.date_from', 'From date'),
            hrLabel('filter.date_to', 'To date'),
        ),
    ];
}

export function AttendanceTab() {
    const { t, locale } = useTranslation();
    const { can } = usePermissions();
    const queryClient = useQueryClient();
    const [bulkOpen, setBulkOpen] = useState(false);
    const refreshSummary = useCallback(() => {
        void queryClient.invalidateQueries({
            queryKey: ATTENDANCE_SUMMARY_QUERY_KEY,
        });
    }, [queryClient]);
    const filterFields = useMemo(() => createFilterFields(locale), [locale]);
    const initialFilters = useMemo(
        () => ({
            search: '',
            month: currentMonth(),
            status: '',
            branch_id: '',
            employee_id: '',
            start_date: '',
            end_date: '',
        }),
        [],
    );

    return (
        <>
            <CrudTabPanel<AttendanceRecordItem, AttendancePayload>
                columns={attendanceColumns}
                apiEndpoint={ATTENDANCE_ENDPOINT}
                queryKey={ATTENDANCE_QUERY_KEY}
                entityName="Attendance"
                toastEntityName={t('page.hr_attendance.entity_name')}
                permissionPrefix="hr_attendance"
                searchPlaceholder={hrLabel(
                    'search_placeholder',
                    'Search employee name or code...',
                )}
                FormComponent={AttendanceFormDialog}
                filterFields={filterFields}
                onMutationSuccess={refreshSummary}
                initialFilters={initialFilters}
                getDeleteMessage={(item) =>
                    t('page.hr_attendance.delete_message', {
                        employee: item.employee_name ?? '-',
                        date: item.attendance_date,
                    })
                }
                header={(filters) => (
                    <AttendanceSummaryCards
                        month={String(filters.month ?? '')}
                        branchId={String(filters.branch_id ?? '')}
                    />
                )}
                toolbarActions={
                    can('hr_attendance.create') ? (
                        <Button
                            size="sm"
                            variant="outline"
                            className="max-md:h-11"
                            onClick={() => setBulkOpen(true)}
                        >
                            <ListPlus className="h-4 w-4 sm:mr-2" />
                            <span>{t('page.hr_attendance.bulk.button')}</span>
                        </Button>
                    ) : undefined
                }
            />
            <AttendanceBulkDialog open={bulkOpen} onOpenChange={setBulkOpen} />
        </>
    );
}
