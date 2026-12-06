'use client';

import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import {
    type ApproveTaxRuleU6FormData,
    type CoretaxExportTemplate,
} from '@/types/tax';
import { handleApiError } from '@/utils/errorHandling';
import { translateOr } from '@/utils/i18nFallback';
import { useMutation, useQueryClient } from '@tanstack/react-query';

import { CORETAX_EXPORT_TEMPLATES_KEY } from '@/hooks/useCoretaxExportTemplates';

interface ApproveCoretaxTemplateU6Variables {
    ulid: string;
    payload: ApproveTaxRuleU6FormData;
}

/**
 * Persetujuan U6 templat ekspor Coretax. Hanya jejak konsultan yang ditulis backend.
 */
export function useApproveCoretaxTemplateU6(onSuccess?: () => void) {
    const { t } = useTranslation();
    const queryClient = useQueryClient();

    return useMutation<
        CoretaxExportTemplate,
        Error,
        ApproveCoretaxTemplateU6Variables
    >({
        mutationFn: async ({ ulid, payload }) => {
            const response = await axios.post(
                `/api/coretax-export-templates/${ulid}/approve-u6`,
                payload,
            );

            return response.data.data as CoretaxExportTemplate;
        },
        onSuccess: () => {
            void queryClient.invalidateQueries({
                queryKey: CORETAX_EXPORT_TEMPLATES_KEY,
            });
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
