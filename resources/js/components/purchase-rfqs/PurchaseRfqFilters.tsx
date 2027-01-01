'use client';

import {
    createSelectFilterField,
    translatedOptions,
    type FieldDescriptor,
} from '@/components/common/filters';
import { PURCHASE_RFQ_STATUSES } from './types';

export function createPurchaseRfqFilterFields(): FieldDescriptor[] {
    return [
        createSelectFilterField(
            'status',
            {
                key: 'purchase_rfq.ui.filter.status',
                fallback: 'Status',
            },
            translatedOptions(
                'purchase_rfq.status.',
                PURCHASE_RFQ_STATUSES.map(
                    (status) => [status, status] as const,
                ),
            ),
            {
                key: 'purchase_rfq.ui.filter.all_statuses',
                fallback: 'All statuses',
            },
        ),
    ];
}
