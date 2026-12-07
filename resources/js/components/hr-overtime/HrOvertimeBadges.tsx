'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { Badge, type BadgeVariant } from '@/components/ui/badge';

const STATUS_VARIANT: Record<string, BadgeVariant> = {
    draft: 'warning',
    pending_approval: 'info',
    approved: 'success',
    rejected: 'destructive-soft',
    cancelled: 'neutral',
};

export function HrOvertimeStatusBadge({
    status,
}: Readonly<{ status: string }>) {
    return (
        <Badge variant={STATUS_VARIANT[status] ?? 'outline'}>
            <LabelText
                label={{
                    key: `page.hr_overtime.status.${status}`,
                    fallback: status,
                }}
            />
        </Badge>
    );
}

export function HrOvertimeDayTypeBadge({
    dayType,
}: Readonly<{ dayType: string }>) {
    return (
        <Badge variant="outline">
            <LabelText
                label={{
                    key: `page.hr_overtime.day_type.${dayType}`,
                    fallback: dayType,
                }}
            />
        </Badge>
    );
}
