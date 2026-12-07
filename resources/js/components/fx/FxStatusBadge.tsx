'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { Badge } from '@/components/ui/badge';

export type FxBadgeVariant =
    | 'success'
    | 'warning'
    | 'info'
    | 'neutral'
    | 'outline';

const REVALUATION_STATUS_VARIANT: Record<string, FxBadgeVariant> = {
    draft: 'warning',
    posted: 'success',
    reversed: 'neutral',
};

export function FxRevaluationStatusBadge({
    status,
}: Readonly<{ status: string }>) {
    return (
        <Badge variant={REVALUATION_STATUS_VARIANT[status] ?? 'outline'}>
            <LabelText
                label={{
                    key: `fx.revaluation_status.${status}`,
                    fallback: status,
                }}
            />
        </Badge>
    );
}

export function FxRateTypeBadge({ rateType }: Readonly<{ rateType: string }>) {
    const isTax = rateType === 'tax_kmk';
    return (
        <Badge variant={isTax ? 'info' : 'secondary'}>
            <LabelText
                label={{
                    key: `fx.rate_type.${rateType}`,
                    fallback: isTax ? 'Tax (KMK)' : 'Commercial (PSAK 10)',
                }}
            />
        </Badge>
    );
}

export function FxActiveBadge({ active }: Readonly<{ active: boolean }>) {
    return (
        <Badge variant={active ? 'success' : 'neutral'}>
            <LabelText
                label={
                    active
                        ? {
                              key: 'fx.currency_status.active',
                              fallback: 'Active',
                          }
                        : {
                              key: 'fx.currency_status.inactive',
                              fallback: 'Inactive',
                          }
                }
            />
        </Badge>
    );
}
