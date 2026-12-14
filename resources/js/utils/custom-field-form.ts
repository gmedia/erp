import {
    CUSTOM_FIELD_VALIDATION_KEYS,
    type CustomFieldDefinition,
    type CustomFieldDefinitionPayload,
    type CustomFieldEntity,
    type CustomFieldOptions,
    type CustomFieldType,
    type CustomFieldValidation,
} from '@/types/custom-field';
import type { CustomFieldFormValues } from '@/utils/custom-field-schemas';

export function getCustomFieldFormDefaults(
    entity?: CustomFieldDefinition | null,
): CustomFieldFormValues {
    const validation = entity?.validation ?? {};
    const str = (value: unknown) =>
        value === undefined || value === null ? '' : String(value);

    return {
        entity: entity?.entity ?? '',
        code: entity?.code ?? '',
        label: entity?.label ?? '',
        type: entity?.type ?? 'text',
        options:
            entity?.type === 'select' ? (entity.options?.values ?? []) : [],
        required: entity?.required ?? false,
        is_active: entity?.is_active ?? true,
        sort_order: str(entity?.sort_order ?? 0),
        relation_entity:
            entity?.type === 'relation' ? str(entity.options?.entity) : '',
        min_length: str(validation.min_length),
        max_length: str(validation.max_length),
        min: str(validation.min),
        max: str(validation.max),
        decimal_places: str(validation.decimal_places),
        min_date: str(validation.min_date),
        max_date: str(validation.max_date),
    };
}

export function buildCustomFieldValidation(
    values: CustomFieldFormValues,
): CustomFieldValidation | null {
    const allowed =
        CUSTOM_FIELD_VALIDATION_KEYS[values.type as CustomFieldType] ?? [];
    const candidates: Record<string, string> = {
        min_length: values.min_length,
        max_length: values.max_length,
        min: values.min,
        max: values.max,
        decimal_places: values.decimal_places,
        min_date: values.min_date,
        max_date: values.max_date,
    };

    const result: Record<string, number | string> = {};
    for (const key of allowed) {
        const raw = candidates[key] ?? '';
        if (raw === '') {
            continue;
        }
        result[key] = key.endsWith('_date') ? raw : Number(raw);
    }

    return Object.keys(result).length > 0
        ? (result as CustomFieldValidation)
        : null;
}

export function buildCustomFieldPayload(
    values: CustomFieldFormValues,
): CustomFieldDefinitionPayload {
    const isSelect = values.type === 'select';
    const isRelation = values.type === 'relation';

    let options: CustomFieldOptions | null = null;
    if (isSelect) {
        options = {
            values: values.options
                .map((value) => value.trim())
                .filter((value) => value !== ''),
        };
    } else if (isRelation) {
        options = {
            entity: values.relation_entity as CustomFieldEntity,
        };
    }

    return {
        entity: values.entity as CustomFieldEntity,
        code: values.code,
        label: values.label.trim(),
        type: values.type as CustomFieldType,
        options,
        validation: buildCustomFieldValidation(values),
        required: values.required,
        is_active: values.is_active,
        sort_order: Number(values.sort_order),
    };
}
