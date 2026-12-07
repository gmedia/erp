'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { FxPageShell } from '@/components/fx/FxPageShell';
import { AttendanceTab } from '@/components/hr-attendance/AttendanceTab';
import { PublicHolidaysTab } from '@/components/hr-attendance/PublicHolidaysTab';
import { WorkShiftsTab } from '@/components/hr-attendance/WorkShiftsTab';
import { hrLabel } from '@/components/hr-attendance/hr-attendance-helpers';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import type { BreadcrumbItem } from '@/types';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'HR & Payroll', titleKey: 'menu.hr_payroll', href: '#' },
    {
        title: 'Attendance',
        titleKey: 'menu.hr_attendance',
        href: '/hr/attendance',
    },
];

export default function HrAttendancePage() {
    return (
        <FxPageShell
            breadcrumbs={breadcrumbs}
            pageTitle="Attendance"
            title={<LabelText label={hrLabel('title', 'Attendance')} />}
            description={
                <LabelText
                    label={hrLabel(
                        'description',
                        'Daily attendance, work shifts, and public holidays.',
                    )}
                />
            }
        >
            <Tabs defaultValue="attendance" className="w-full">
                <TabsList>
                    <TabsTrigger value="attendance">
                        <LabelText
                            label={hrLabel('tab.attendance', 'Attendance')}
                        />
                    </TabsTrigger>
                    <TabsTrigger value="shifts">
                        <LabelText label={hrLabel('tab.shifts', 'Shifts')} />
                    </TabsTrigger>
                    <TabsTrigger value="holidays">
                        <LabelText
                            label={hrLabel('tab.holidays', 'Public Holidays')}
                        />
                    </TabsTrigger>
                </TabsList>
                <TabsContent value="attendance">
                    <AttendanceTab />
                </TabsContent>
                <TabsContent value="shifts">
                    <WorkShiftsTab />
                </TabsContent>
                <TabsContent value="holidays">
                    <PublicHolidaysTab />
                </TabsContent>
            </Tabs>
        </FxPageShell>
    );
}
