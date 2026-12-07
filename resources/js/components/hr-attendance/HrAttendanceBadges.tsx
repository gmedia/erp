'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { Badge, type BadgeVariant } from '@/components/ui/badge';
import { type AttendanceStatus } from '@/types/hr-attendance';
import { hrLabel } from './hr-attendance-helpers';

const STATUS_VARIANT: Record<AttendanceStatus, BadgeVariant> = {
    present: 'success',
    late: 'warning',
    absent: 'destructive-soft',
    leave: 'info',
    holiday: 'outline',
    half_day: 'neutral',
};

export function AttendanceStatusBadge({
    status,
}: Readonly<{ status: AttendanceStatus }>) {
    return (
        <Badge variant={STATUS_VARIANT[status] ?? 'outline'}>
            <LabelText label={hrLabel(`status.${status}`, status)} />
        </Badge>
    );
}

export function YesNoBadge({
    value,
    yesKey,
    noKey,
    yesFallback,
    noFallback,
}: Readonly<{
    value: boolean;
    yesKey: string;
    noKey: string;
    yesFallback: string;
    noFallback: string;
}>) {
    return (
        <Badge variant={value ? 'info' : 'outline'}>
            <LabelText
                label={
                    value
                        ? hrLabel(yesKey, yesFallback)
                        : hrLabel(noKey, noFallback)
                }
            />
        </Badge>
    );
}
