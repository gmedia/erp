'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { Badge, type BadgeVariant } from '@/components/ui/badge';

const STATUS_VARIANT: Record<string, BadgeVariant> = {
    draft: 'warning',
    pending_approval: 'info',
    approved: 'info',
    posted: 'success',
    reversed: 'neutral',
    cancelled: 'neutral',
};

export function IntercompanyStatusBadge({
    status,
}: Readonly<{ status: string }>) {
    return (
        <Badge variant={STATUS_VARIANT[status] ?? 'outline'}>
            <LabelText
                label={{
                    key: `page.intercompany.status.${status}`,
                    fallback: status,
                }}
            />
        </Badge>
    );
}

export function IntercompanyTypeBadge({ type }: Readonly<{ type: string }>) {
    return (
        <Badge variant="outline">
            <LabelText
                label={{
                    key: `page.intercompany.type.${type}`,
                    fallback: type,
                }}
            />
        </Badge>
    );
}

export function IntercompanyMatchBadge({
    status,
}: Readonly<{ status: 'matched' | 'mismatch' }>) {
    return (
        <Badge variant={status === 'matched' ? 'success' : 'destructive-soft'}>
            <LabelText
                label={{
                    key: `page.intercompany.match.${status}`,
                    fallback: status === 'matched' ? 'Matched' : 'Mismatch',
                }}
            />
        </Badge>
    );
}

export function IntercompanyActiveBadge({
    active,
}: Readonly<{ active: boolean }>) {
    return (
        <Badge variant={active ? 'success' : 'neutral'}>
            <LabelText
                label={{
                    key: active
                        ? 'page.intercompany.rule.active'
                        : 'page.intercompany.rule.inactive',
                    fallback: active ? 'Active' : 'Inactive',
                }}
            />
        </Badge>
    );
}
