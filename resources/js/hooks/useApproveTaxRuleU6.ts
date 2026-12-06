'use client';

import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { handleApiError } from '@/utils/errorHandling';
import { translateOr } from '@/utils/i18nFallback';
import { useMutation, useQueryClient } from '@tanstack/react-query';

import type { ApproveTaxRuleU6FormData, TaxRule } from '@/types/tax';

interface ApproveTaxRuleU6Variables {
    ulid: string;
    payload: ApproveTaxRuleU6FormData;
}

export function useApproveTaxRuleU6(onSuccess?: () => void) {
    const { t } = useTranslation();
    const queryClient = useQueryClient();

    return useMutation<TaxRule, Error, ApproveTaxRuleU6Variables>({
        mutationFn: async ({ ulid, payload }) => {
            const response = await axios.post(
                `/api/tax-rules/${ulid}/approve-u6`,
                payload,
            );

            return response.data.data as TaxRule;
        },
        onSuccess: () => {
            void queryClient.invalidateQueries({ queryKey: ['tax-rules'] });
            onSuccess?.();
        },
        onError: (error) => {
            handleApiError(
                error,
                translateOr(
                    t,
                    'tax_master.u6_approve_failed',
                    'Failed to approve U6.',
                ),
            );
        },
    });
}
