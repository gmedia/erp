'use client';

import { useNavigate } from 'react-router-dom';

import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/contexts/i18n-context';

export type RecruitmentSection = 'vacancies' | 'applicants' | 'offers';

const SECTION_PATH: Record<RecruitmentSection, string> = {
    vacancies: '/hr/recruitment/vacancies',
    applicants: '/hr/recruitment/applicants',
    offers: '/hr/recruitment/offers',
};

export function RecruitmentTabs({
    active,
}: Readonly<{ active: RecruitmentSection }>) {
    const { t } = useTranslation();
    const navigate = useNavigate();

    return (
        <Tabs
            value={active}
            onValueChange={(value) =>
                navigate(SECTION_PATH[value as RecruitmentSection])
            }
        >
            <TabsList>
                <TabsTrigger value="vacancies">
                    {t('page.recruitment.tab_vacancies')}
                </TabsTrigger>
                <TabsTrigger value="applicants">
                    {t('page.recruitment.tab_applicants')}
                </TabsTrigger>
                <TabsTrigger value="offers">
                    {t('page.recruitment.tab_offers')}
                </TabsTrigger>
            </TabsList>
        </Tabs>
    );
}
