'use client';

import { Badge } from '@/components/ui/badge';
import { useTranslation } from '@/contexts/i18n-context';

import type { ApplicantStage, OfferStatus, VacancyStatus } from './types';

const VACANCY_BADGE: Record<
    VacancyStatus,
    'outline' | 'success' | 'warning' | 'destructive-soft' | 'secondary'
> = {
    draft: 'outline',
    open: 'success',
    closed: 'secondary',
    cancelled: 'destructive-soft',
};

const STAGE_BADGE: Record<
    ApplicantStage,
    'outline' | 'success' | 'warning' | 'destructive-soft' | 'secondary'
> = {
    applied: 'outline',
    screening: 'secondary',
    interview: 'secondary',
    offer: 'warning',
    hired: 'success',
    rejected: 'destructive-soft',
    withdrawn: 'outline',
};

const OFFER_BADGE: Record<
    OfferStatus,
    'outline' | 'success' | 'warning' | 'destructive-soft' | 'secondary'
> = {
    draft: 'outline',
    sent: 'secondary',
    accepted: 'success',
    declined: 'destructive-soft',
    expired: 'outline',
};

export function VacancyStatusBadge({
    status,
}: Readonly<{ status: VacancyStatus }>) {
    const { t } = useTranslation();

    return (
        <Badge variant={VACANCY_BADGE[status]}>
            {t(`page.recruitment.status_${status}`)}
        </Badge>
    );
}

export function StageBadge({ stage }: Readonly<{ stage: ApplicantStage }>) {
    const { t } = useTranslation();

    return (
        <Badge variant={STAGE_BADGE[stage]}>
            {t(`page.recruitment.stage_${stage}`)}
        </Badge>
    );
}

export function OfferStatusBadge({
    status,
}: Readonly<{ status: OfferStatus }>) {
    const { t } = useTranslation();

    return (
        <Badge variant={OFFER_BADGE[status]}>
            {t(`page.recruitment.status_${status}`)}
        </Badge>
    );
}
