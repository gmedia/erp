'use client';

import { EntityCustomFieldInputs } from '@/components/custom-fields/EntityCustomFieldInputs';
import { useEntityCustomFieldDefinitions } from '@/components/custom-fields/useEntityCustomFieldDefinitions';
import type { CustomFieldEntity } from '@/types/custom-field';
import { memo } from 'react';

function EntityCustomFieldsSectionInner({
    entity,
}: Readonly<{ entity: CustomFieldEntity }>) {
    const { definitions, isEnabled } = useEntityCustomFieldDefinitions(entity);

    if (!isEnabled || definitions.length === 0) {
        return null;
    }

    return (
        <div
            className="flex flex-col gap-4 border-t pt-4"
            data-testid="entity-custom-fields"
        >
            <EntityCustomFieldInputs definitions={definitions} />
        </div>
    );
}

export const EntityCustomFieldsSection = memo(EntityCustomFieldsSectionInner);
