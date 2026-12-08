'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { FxPageShell } from '@/components/fx/FxPageShell';
import { TimesheetKpiRow } from '@/components/project-timesheets/TimesheetKpiRow';
import { TimesheetsPanel } from '@/components/project-timesheets/TimesheetsPanel';
import { useTimesheetKpis } from '@/components/project-timesheets/timesheet-api';
import { Alert, AlertDescription } from '@/components/ui/alert';
import type { BreadcrumbItem } from '@/types';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Projects', titleKey: 'menu.projects', href: '#' },
    {
        title: 'Project Timesheets',
        titleKey: 'menu.project_timesheets',
        href: '/projects/timesheets',
    },
];

export default function ProjectTimesheetsPage() {
    const kpis = useTimesheetKpis('admin');

    return (
        <FxPageShell
            breadcrumbs={breadcrumbs}
            pageTitle="Project Timesheets"
            title={
                <LabelText
                    label={{
                        key: 'menu.project_timesheets',
                        fallback: 'Project Timesheets',
                    }}
                />
            }
            description={
                <LabelText
                    label={{
                        key: 'page.project_timesheets.description',
                        fallback:
                            'Weekly project hours per employee, checked against HRM attendance and approved with separation of duties.',
                    }}
                />
            }
        >
            {kpis.isError ? (
                <Alert variant="destructive" data-testid="timesheet-kpi-error">
                    <AlertDescription>
                        <LabelText
                            label={{
                                key: 'page.project_timesheets.kpi.load_failed',
                                fallback: 'Failed to load timesheet summary.',
                            }}
                        />
                    </AlertDescription>
                </Alert>
            ) : (
                <TimesheetKpiRow
                    kpis={
                        kpis.data ?? {
                            totalHours: 0,
                            billableHours: 0,
                            awaitingApproval: 0,
                            approved: 0,
                        }
                    }
                />
            )}
            <TimesheetsPanel scope="admin" />
        </FxPageShell>
    );
}
