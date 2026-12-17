'use client';

import { ENTITY_CUSTOM_FIELD_DEFINITIONS_KEY } from '@/components/custom-fields/useEntityCustomFieldDefinitions';
import { useOptionalTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import type {
    CustomFieldDefinition,
    CustomFieldDefinitionPayload,
} from '@/types/custom-field';
import { handleApiError } from '@/utils/errorHandling';
import { translateOr } from '@/utils/i18nFallback';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';

const ENDPOINT = '/api/custom-field-definitions';
export const CUSTOM_FIELD_QUERY_KEY = ['custom-field-definitions'];

interface SaveVars {
    ulid?: string;
    payload: CustomFieldDefinitionPayload;
}

export function useCustomFieldMutations(onSaved: () => void) {
    const queryClient = useQueryClient();
    const { t } = useOptionalTranslation();

    return useMutation<CustomFieldDefinition, Error, SaveVars>({
        mutationFn: async ({ ulid, payload }) => {
            const response = ulid
                ? await axios.put(`${ENDPOINT}/${ulid}`, payload)
                : await axios.post(ENDPOINT, payload);
            return (response.data?.data ??
                response.data) as CustomFieldDefinition;
        },
        onSuccess: (_data, vars) => {
            void queryClient.invalidateQueries({
                queryKey: CUSTOM_FIELD_QUERY_KEY,
            });
            void queryClient.invalidateQueries({
                queryKey: [ENTITY_CUSTOM_FIELD_DEFINITIONS_KEY],
            });
            toast.success(
                translateOr(
                    t,
                    vars.ulid
                        ? 'custom_fields.saved_updated'
                        : 'custom_fields.saved_created',
                    vars.ulid ? 'Custom field updated' : 'Custom field created',
                ),
            );
            onSaved();
        },
        onError: (error) => {
            handleApiError(
                error,
                translateOr(
                    t,
                    'custom_fields.save_failed',
                    'Failed to save custom field',
                ),
            );
        },
    });
}
