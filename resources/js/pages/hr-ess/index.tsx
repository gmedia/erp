'use client';

import { PageHeader } from '@/components/common/PageHeader';
import { EssAttendanceTab } from '@/components/hr-ess/EssAttendanceTab';
import { EssEmptyState } from '@/components/hr-ess/EssEmptyState';
import { EssLeaveTab } from '@/components/hr-ess/EssLeaveTab';
import { EssOvertimeTab } from '@/components/hr-ess/EssOvertimeTab';
import { EssPayslipTab } from '@/components/hr-ess/EssPayslipTab';
import { EssTimesheetTab } from '@/components/hr-ess/EssTimesheetTab';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Skeleton } from '@/components/ui/skeleton';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useAuth } from '@/contexts/auth-context';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import AppLayout from '@/layouts/app-layout';
import { ShieldAlert, UserRoundX } from 'lucide-react';
import { Helmet } from 'react-helmet-async';

/**
 * Portal Employee Self-Service (`/ess`). Identitas karyawan selalu diresolusi di server dari
 * akun login; klien tidak pernah mengirim `employee_id`. Akun tanpa data karyawan atau tanpa
 * izin `ess` melihat keadaan kosong informatif, bukan error.
 */
export default function HrEssPage() {
    const { t } = useTranslation();
    const { employee, isLoading } = useAuth();
    const { can } = usePermissions();
    const pageTitle = t('page.hr_ess.title');
    const hasBranch = employee?.current_employment?.branch_id != null;

    let content: React.ReactNode;
    if (isLoading) {
        content = <Skeleton className="h-48 w-full bg-muted" />;
    } else if (!employee) {
        content = (
            <EssEmptyState
                icon={UserRoundX}
                title={t('page.hr_ess.not_linked_title')}
                description={t('page.hr_ess.not_linked_description')}
                testId="ess-not-linked"
            />
        );
    } else if (!can('ess')) {
        content = (
            <EssEmptyState
                icon={ShieldAlert}
                title={t('page.hr_ess.no_access_title')}
                description={t('page.hr_ess.no_access_description')}
                testId="ess-no-access"
            />
        );
    } else {
        content = (
            <>
                {hasBranch ? null : (
                    <Alert data-testid="ess-no-placement">
                        <AlertTitle>
                            {t('page.hr_ess.no_placement_title')}
                        </AlertTitle>
                        <AlertDescription>
                            {t('page.hr_ess.no_placement_description')}
                        </AlertDescription>
                    </Alert>
                )}
                <Tabs defaultValue="attendance">
                    <TabsList
                        scrollHint
                        className="max-w-full justify-start overflow-x-auto"
                    >
                        <TabsTrigger value="attendance">
                            {t('page.hr_ess.tab_attendance')}
                        </TabsTrigger>
                        <TabsTrigger value="leave">
                            {t('page.hr_ess.tab_leave')}
                        </TabsTrigger>
                        <TabsTrigger value="overtime">
                            {t('page.hr_ess.tab_overtime')}
                        </TabsTrigger>
                        <TabsTrigger value="payslip">
                            {t('page.hr_ess.tab_payslip')}
                        </TabsTrigger>
                        <TabsTrigger value="timesheets">
                            {t('page.hr_ess.tab_timesheets')}
                        </TabsTrigger>
                    </TabsList>
                    <TabsContent value="attendance">
                        <EssAttendanceTab hasBranch={hasBranch} />
                    </TabsContent>
                    <TabsContent value="leave">
                        <EssLeaveTab />
                    </TabsContent>
                    <TabsContent value="overtime">
                        <EssOvertimeTab />
                    </TabsContent>
                    <TabsContent value="payslip">
                        <EssPayslipTab />
                    </TabsContent>
                    <TabsContent value="timesheets">
                        <EssTimesheetTab />
                    </TabsContent>
                </Tabs>
            </>
        );
    }

    return (
        <>
            <Helmet>
                <title>{pageTitle}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    { title: t('menu.dashboard'), href: '/dashboard' },
                    { title: pageTitle, href: '/ess' },
                ]}
            >
                <div className="flex w-full flex-col gap-3 overflow-x-auto p-4 max-md:gap-0.5 max-md:px-2 max-md:py-1">
                    <PageHeader
                        title={pageTitle}
                        description={t('page.hr_ess.description')}
                    />
                    {content}
                </div>
            </AppLayout>
        </>
    );
}
