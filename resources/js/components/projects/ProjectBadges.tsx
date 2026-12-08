'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { Badge, type BadgeVariant } from '@/components/ui/badge';

const PROJECT_VARIANT: Record<string, BadgeVariant> = {
    draft: 'neutral',
    active: 'success',
    on_hold: 'warning',
    completed: 'info',
    cancelled: 'destructive-soft',
};

const TASK_VARIANT: Record<string, BadgeVariant> = {
    todo: 'neutral',
    in_progress: 'info',
    completed: 'success',
    cancelled: 'destructive-soft',
};

const MILESTONE_VARIANT: Record<string, BadgeVariant> = {
    pending: 'warning',
    achieved: 'success',
    billed: 'info',
    cancelled: 'destructive-soft',
};

function StatusBadge({
    prefix,
    value,
    variants,
}: Readonly<{
    prefix: string;
    value: string;
    variants: Record<string, BadgeVariant>;
}>) {
    return (
        <Badge variant={variants[value] ?? 'outline'}>
            <LabelText label={{ key: `${prefix}.${value}`, fallback: value }} />
        </Badge>
    );
}

export function ProjectStatusBadge({ status }: Readonly<{ status: string }>) {
    return (
        <StatusBadge
            prefix="page.projects.status"
            value={status}
            variants={PROJECT_VARIANT}
        />
    );
}

export function ProjectTaskStatusBadge({
    status,
}: Readonly<{ status: string }>) {
    return (
        <StatusBadge
            prefix="page.projects.task_status"
            value={status}
            variants={TASK_VARIANT}
        />
    );
}

export function ProjectMilestoneStatusBadge({
    status,
}: Readonly<{ status: string }>) {
    return (
        <StatusBadge
            prefix="page.projects.milestone_status"
            value={status}
            variants={MILESTONE_VARIANT}
        />
    );
}
