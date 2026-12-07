'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { Badge, type BadgeVariant } from '@/components/ui/badge';

const TIMESHEET_VARIANT: Record<string, BadgeVariant> = {
    draft: 'neutral',
    submitted: 'info',
    approved: 'success',
    rejected: 'destructive-soft',
};

export function TimesheetStatusBadge({ status }: Readonly<{ status: string }>) {
    return (
        <Badge variant={TIMESHEET_VARIANT[status] ?? 'outline'}>
            <LabelText
                label={{
                    key: `page.project_timesheets.status.${status}`,
                    fallback: status,
                }}
            />
        </Badge>
    );
}
