'use client';

import { formatCustomFieldValue } from '@/components/custom-fields/customFieldDisplay';
import type { CustomFieldDefinition } from '@/types/custom-field';
import type { ColumnDef } from '@tanstack/react-table';

type CustomFieldRow = {
    custom_fields?: Record<string, unknown> | null;
};

export function buildEntityCustomFieldColumns<T extends CustomFieldRow>(
    definitions: CustomFieldDefinition[],
    labels: { yes: string; no: string },
): ColumnDef<T>[] {
    return definitions.map(
        (definition): ColumnDef<T> => ({
            id: `custom_field_${definition.code}`,
            accessorFn: (row) => row.custom_fields?.[definition.code] ?? null,
            header: definition.label,
            enableSorting: false,
            meta: {
                headerLabel: definition.label,
                mobileLabel: definition.label,
                mobile: 'detail',
            },
            cell: ({ row }) => (
                <div className="max-w-56 truncate">
                    {formatCustomFieldValue(
                        definition,
                        row.original.custom_fields?.[definition.code],
                        labels.yes,
                        labels.no,
                    )}
                </div>
            ),
        }),
    );
}
