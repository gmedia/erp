'use client';

import axios from '@/lib/axios';
import { useQuery } from '@tanstack/react-query';
import {
    CUSTOMER_DOWN_PAYMENT_ENDPOINT,
    CUSTOMER_DOWN_PAYMENT_QUERY_KEY,
    type EligibleDownPaymentInvoice,
} from './customer-down-payments-helpers';

export function useEligibleInvoices(ulid: string | null) {
    return useQuery<EligibleDownPaymentInvoice[]>({
        queryKey: [
            ...CUSTOMER_DOWN_PAYMENT_QUERY_KEY,
            'eligible-invoices',
            ulid,
        ],
        enabled: ulid !== null,
        queryFn: async () => {
            const response = await axios.get<{
                data: EligibleDownPaymentInvoice[];
            }>(`${CUSTOMER_DOWN_PAYMENT_ENDPOINT}/${ulid}/eligible-invoices`, {
                params: { per_page: 100 },
            });

            return response.data.data ?? [];
        },
    });
}
