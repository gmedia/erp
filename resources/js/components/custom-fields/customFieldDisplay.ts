import type { CustomFieldDefinition } from '@/types/custom-field';

export function formatCustomFieldValue(
    definition: CustomFieldDefinition,
    value: unknown,
    yesLabel: string,
    noLabel: string,
): string {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    if (definition.type === 'boolean') {
        return value ? yesLabel : noLabel;
    }

    if (definition.type === 'multi_select') {
        return Array.isArray(value) && value.length > 0
            ? value.map(String).join(', ')
            : '-';
    }

    if (definition.type === 'decimal' || definition.type === 'number') {
        const numeric = Number(value);

        return Number.isFinite(numeric)
            ? numeric.toLocaleString('id-ID', {
                  maximumFractionDigits: definition.type === 'decimal' ? 6 : 0,
              })
            : String(value);
    }

    if (definition.type === 'calculated') {
        return String(value);
    }

    if (definition.type === 'date') {
        const date = new Date(`${String(value)}T00:00:00`);

        return Number.isNaN(date.getTime())
            ? String(value)
            : date.toLocaleDateString('id-ID');
    }

    return String(value);
}
