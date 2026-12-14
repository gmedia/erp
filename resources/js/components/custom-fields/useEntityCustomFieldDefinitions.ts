'use client';

import { usePermissions } from '@/hooks/usePermissions';
import axios from '@/lib/axios';
import type {
    CustomFieldDefinition,
    CustomFieldEntity,
} from '@/types/custom-field';
import { useQuery } from '@tanstack/react-query';

export const ENTITY_CUSTOM_FIELD_DEFINITIONS_KEY =
    'custom-field-definitions-entity';

export function useEntityCustomFieldDefinitions(entity: CustomFieldEntity): {
    definitions: CustomFieldDefinition[];
    isEnabled: boolean;
} {
    const { can } = usePermissions();
    const isEnabled = can('custom_field');

    const { data } = useQuery<CustomFieldDefinition[]>({
        queryKey: [ENTITY_CUSTOM_FIELD_DEFINITIONS_KEY, entity],
        enabled: isEnabled,
        staleTime: 60_000,
        queryFn: async () => {
            const response = await axios.get('/api/custom-field-definitions', {
                params: { entity, is_active: true, per_page: 100 },
            });

            return response.data.data as CustomFieldDefinition[];
        },
    });

    return { definitions: data ?? [], isEnabled };
}
