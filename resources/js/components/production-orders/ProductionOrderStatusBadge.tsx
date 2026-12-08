'use client';

import { LabelText } from '@/components/common/TranslatedText';
import { Badge } from '@/components/ui/badge';
import type { ProductionOrderStatus } from '@/types/manufacturing-production-order';
import { PRODUCTION_ORDER_STATUS_VARIANT } from './production-order-helpers';

export function ProductionOrderStatusBadge({
    status,
}: Readonly<{ status: ProductionOrderStatus }>) {
    return (
        <Badge variant={PRODUCTION_ORDER_STATUS_VARIANT[status] ?? 'outline'}>
            <LabelText
                label={{
                    key: `page.production_orders.status.${status}`,
                    fallback: status,
                }}
            />
        </Badge>
    );
}
