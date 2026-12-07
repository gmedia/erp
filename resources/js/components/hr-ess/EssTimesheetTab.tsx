'use client';

import { TimesheetsPanel } from '@/components/project-timesheets/TimesheetsPanel';

/** Tab Timesheet Saya: timesheet proyek milik karyawan login lewat `/api/ess/timesheets`. */
export function EssTimesheetTab() {
    return (
        <div className="grid gap-3" data-testid="ess-timesheets-tab">
            <TimesheetsPanel scope="ess" />
        </div>
    );
}
