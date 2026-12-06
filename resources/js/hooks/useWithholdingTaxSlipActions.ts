'use client';

import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { type WithholdingTaxSlip } from '@/types/tax';
import { handleApiError } from '@/utils/errorHandling';
import { translateOr } from '@/utils/i18nFallback';
import { useMutation, useQueryClient } from '@tanstack/react-query';

const WITHHOLDING_TAX_SLIPS_KEY = ['withholding-tax-slips'];

export type WithholdingTaxSlipActionName = 'issue' | 'void';

interface WithholdingTaxSlipActionVariables {
    ulid: string;
    action: WithholdingTaxSlipActionName;
}

/**
 * Aksi status Bukti Potong PPh (terbit/batal). Route key ULID, bukan id numerik.
 */
export function useWithholdingTaxSlipActions(onSuccess?: () => void) {
    const { t } = useTranslation();
    const queryClient = useQueryClient();

    return useMutation<
        WithholdingTaxSlip,
        Error,
        WithholdingTaxSlipActionVariables
    >({
        mutationFn: async ({ ulid, action }) => {
            const response = await axios.post(
                `/api/withholding-tax-slips/${ulid}/${action}`,
            );

            return response.data.data as WithholdingTaxSlip;
        },
        onSuccess: () => {
            void queryClient.invalidateQueries({
                queryKey: WITHHOLDING_TAX_SLIPS_KEY,
            });
            onSuccess?.();
        },
        onError: (error) => {
            handleApiError(
                error,
                translateOr(
                    t,
                    'withholding_tax_slips.action_failed',
                    'Failed to update the withholding tax slip.',
                ),
            );
        },
    });
}
