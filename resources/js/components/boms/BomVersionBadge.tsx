'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { Badge } from '@/components/ui/badge';
import type { BomVersionStatus } from '@/types/manufacturing-bom';
import { BOM_VERSION_VARIANT } from './bom-helpers';

export function BomVersionStatusBadge({
    status,
}: Readonly<{ status: BomVersionStatus }>) {
    return (
        <Badge variant={BOM_VERSION_VARIANT[status] ?? 'outline'}>
            <LabelText
                label={{
                    key: `page.boms.status.${status}`,
                    fallback: status,
                }}
            />
        </Badge>
    );
}
