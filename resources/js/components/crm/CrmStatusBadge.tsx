'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { Badge } from '@/components/ui/badge';

import { crmEnumLabel, crmStatusVariant } from './crm-helpers';

type CrmEnumGroup = Parameters<typeof crmEnumLabel>[0];

type CrmStatusBadgeProps = {
    group: CrmEnumGroup;
    value: string | null | undefined;
};

/** Badge tahap/status CRM dengan label terjemahan dan varian semantik. */
export function CrmStatusBadge({
    group,
    value,
}: Readonly<CrmStatusBadgeProps>) {
    return (
        <Badge variant={crmStatusVariant(value)}>
            <LabelText label={crmEnumLabel(group, value)} />
        </Badge>
    );
}
