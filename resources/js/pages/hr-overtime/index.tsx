'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { FxPageShell } from '@/components/fx/FxPageShell';
import { OvertimeRateConfigsTab } from '@/components/hr-overtime/OvertimeRateConfigsTab';
import { OvertimeRequestsTab } from '@/components/hr-overtime/OvertimeRequestsTab';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import type { BreadcrumbItem } from '@/types';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'HR & Payroll', titleKey: 'menu.hr_payroll', href: '#' },
    {
        title: 'Overtime',
        titleKey: 'menu.hr_overtime',
        href: '/hr/overtime',
    },
];

export default function HrOvertimePage() {
    return (
        <FxPageShell
            breadcrumbs={breadcrumbs}
            pageTitle="Overtime"
            title={
                <LabelText
                    label={{
                        key: 'page.hr_overtime.title',
                        fallback: 'Overtime',
                    }}
                />
            }
            description={
                <LabelText
                    label={{
                        key: 'page.hr_overtime.description',
                        fallback:
                            'Overtime requests and PP 35/2021 overtime rate rules.',
                    }}
                />
            }
        >
            <Tabs defaultValue="requests" className="w-full">
                <TabsList>
                    <TabsTrigger value="requests">
                        <LabelText
                            label={{
                                key: 'page.hr_overtime.tab.requests',
                                fallback: 'Overtime Requests',
                            }}
                        />
                    </TabsTrigger>
                    <TabsTrigger value="rates">
                        <LabelText
                            label={{
                                key: 'page.hr_overtime.tab.rates',
                                fallback: 'Overtime Rate Rules',
                            }}
                        />
                    </TabsTrigger>
                </TabsList>
                <TabsContent value="requests">
                    <OvertimeRequestsTab />
                </TabsContent>
                <TabsContent value="rates">
                    <OvertimeRateConfigsTab />
                </TabsContent>
            </Tabs>
        </FxPageShell>
    );
}
