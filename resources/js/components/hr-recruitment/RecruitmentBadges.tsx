'use client';

import type { ComponentProps } from 'react';

import { Badge } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/i18n-context';

import type { ApplicantStage, OfferStatus, VacancyStatus } from './types';

type BadgeVariant = ComponentProps<typeof Badge>['variant'];

const VACANCY_BADGE: Record<VacancyStatus, BadgeVariant> = {
    draft: 'outline',
    open: 'success',
    closed: 'secondary',
    cancelled: 'destructive-soft',
};

const STAGE_BADGE: Record<ApplicantStage, BadgeVariant> = {
    applied: 'outline',
    screening: 'secondary',
    interview: 'secondary',
    offer: 'warning',
    hired: 'success',
    rejected: 'destructive-soft',
    withdrawn: 'outline',
};

const OFFER_BADGE: Record<OfferStatus, BadgeVariant> = {
    draft: 'outline',
    sent: 'secondary',
    accepted: 'success',
    declined: 'destructive-soft',
    expired: 'outline',
};

function RecruitmentStatusBadge({
    variant,
    labelKey,
}: Readonly<{ variant: BadgeVariant; labelKey: string }>) {
    const { t } = useTranslation();

    return <Badge variant={variant}>{t(labelKey)}</Badge>;
}

export function VacancyStatusBadge({
    status,
}: Readonly<{ status: VacancyStatus }>) {
    return (
        <RecruitmentStatusBadge
            variant={VACANCY_BADGE[status]}
            labelKey={`page.recruitment.status_${status}`}
        />
    );
}

export function StageBadge({ stage }: Readonly<{ stage: ApplicantStage }>) {
    return (
        <RecruitmentStatusBadge
            variant={STAGE_BADGE[stage]}
            labelKey={`page.recruitment.stage_${stage}`}
        />
    );
}

export function OfferStatusBadge({
    status,
}: Readonly<{ status: OfferStatus }>) {
    return (
        <RecruitmentStatusBadge
            variant={OFFER_BADGE[status]}
            labelKey={`page.recruitment.status_${status}`}
        />
    );
}
