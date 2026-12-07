'use client';

import { PageHeader } from '@/components/common/PageHeader';
import { BpjsRatesTab } from '@/components/hr-payroll/BpjsRatesTab';
import { EmployeeSalaryTab } from '@/components/hr-payroll/EmployeeSalaryTab';
import { PayrollComponentsTab } from '@/components/hr-payroll/PayrollComponentsTab';
import { Pph21RatesTab } from '@/components/hr-payroll/Pph21RatesTab';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/i18n-context';
import AppLayout from '@/layouts/app-layout';
import { Helmet } from 'react-helmet-async';

export default function HrPayrollSettingsPage() {
    const { t } = useTranslation();
    const pageTitle = t('page.hr_payroll_settings.title');
    const prefix = 'page.hr_payroll_settings';

    return (
        <>
            <Helmet>
                <title>{pageTitle}</title>
            </Helmet>
            <AppLayout
                breadcrumbs={[
                    { title: t('menu.dashboard'), href: '/dashboard' },
                    { title: pageTitle, href: '/hr/payroll-settings' },
                ]}
            >
                <div className="flex w-full flex-col gap-3 overflow-x-auto p-4 max-md:gap-0.5 max-md:px-2 max-md:py-1">
                    <PageHeader
                        title={pageTitle}
                        description={t(`${prefix}.description`)}
                    />
                    <Tabs defaultValue="components">
                        <TabsList>
                            <TabsTrigger value="components">
                                {t(`${prefix}.tab_components`)}
                            </TabsTrigger>
                            <TabsTrigger value="salaries">
                                {t(`${prefix}.tab_salaries`)}
                            </TabsTrigger>
                            <TabsTrigger value="pph21">
                                {t(`${prefix}.tab_pph21`)}
                            </TabsTrigger>
                            <TabsTrigger value="bpjs">
                                {t(`${prefix}.tab_bpjs`)}
                            </TabsTrigger>
                        </TabsList>
                        <TabsContent value="components">
                            <PayrollComponentsTab />
                        </TabsContent>
                        <TabsContent value="salaries">
                            <EmployeeSalaryTab />
                        </TabsContent>
                        <TabsContent value="pph21">
                            <Pph21RatesTab />
                        </TabsContent>
                        <TabsContent value="bpjs">
                            <BpjsRatesTab />
                        </TabsContent>
                    </Tabs>
                </div>
            </AppLayout>
        </>
    );
}
