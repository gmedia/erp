'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { Badge } from '@/components/ui/badge';
import type { MrpRecommendedAction } from '@/types/manufacturing-mrp';
import { MRP_ACTION_VARIANT, actionKind } from './mrp-helpers';

export function MrpActionBadge({
    action,
}: Readonly<{ action: MrpRecommendedAction }>) {
    const kind = actionKind(action);

    return (
        <Badge variant={MRP_ACTION_VARIANT[kind]}>
            <LabelText
                label={{
                    key: `page.mrp.action.${kind}`,
                    fallback: kind,
                }}
            />
        </Badge>
    );
}
