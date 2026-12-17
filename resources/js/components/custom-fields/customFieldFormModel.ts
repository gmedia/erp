import {
    CUSTOM_FIELD_VALIDATION_KEYS,
    CUSTOM_FIELD_VISIBILITY_OPERATORS,
    type CustomFieldDefinition,
    type CustomFieldDefinitionPayload,
    type CustomFieldEntity,
    type CustomFieldOptions,
    type CustomFieldType,
    type CustomFieldValidation,
    type CustomFieldVisibilityOperator,
    type CustomFieldVisibilityRule,
} from '@/types/custom-field';
import { z } from 'zod';

const MSG = 'validation.custom_fields';

export const CUSTOM_FIELD_V2_CODE_PATTERN = /^[a-z][a-z0-9_]{1,59}$/;

/**
 * Atribut target `lookup` yang diizinkan per entity. Cermin dari
 * `CustomFieldEntityLocator::LOOKUP_ALLOWLIST` agar dialog hanya menawarkan
 * atribut yang lolos kontrak backend.
 */
export const CUSTOM_FIELD_LOOKUP_ATTRIBUTES: Record<
    CustomFieldEntity,
    readonly string[]
> = {
    customers: ['name', 'status'],
    suppliers: ['name', 'status'],
    products: ['code', 'name', 'type', 'status'],
    employees: ['employee_id', 'name'],
    assets: ['asset_code', 'name', 'status', 'condition', 'currency'],
    goods_receipts: ['gr_number', 'status', 'currency'],
    delivery_orders: ['delivery_number', 'status'],
    purchase_orders: ['po_number', 'status', 'currency', 'grand_total'],
    sales_orders: ['order_number', 'status', 'currency', 'grand_total'],
    customer_invoices: ['invoice_number', 'status', 'currency', 'grand_total'],
    supplier_bills: ['bill_number', 'status', 'currency', 'grand_total'],
    projects: ['project_number', 'name', 'status', 'billing_type'],
    production_orders: ['order_number', 'status'],
    crm_leads: ['lead_number', 'company_name', 'status', 'source', 'currency'],
    journal_entries: ['entry_number', 'status', 'journal_type'],
};

const NUMERIC_FIELDS = [
    'min_length',
    'max_length',
    'min',
    'max',
    'decimal_places',
] as const;

function nonEmptyOptions(values: string[]): string[] {
    return values.map((value) => value.trim()).filter((value) => value !== '');
}

function serializeVisibilityValue(
    value: CustomFieldVisibilityRule['value'],
): string {
    if (value === null || value === undefined) {
        return '';
    }
    if (Array.isArray(value)) {
        return value.map(String).join(', ');
    }
    return String(value);
}

function parseVisibilityValue(
    operator: CustomFieldVisibilityOperator,
    raw: string,
): string | string[] | undefined {
    if (operator === 'truthy' || operator === 'falsy') {
        return undefined;
    }
    if (operator === 'in') {
        return raw
            .split(',')
            .map((item) => item.trim())
            .filter((item) => item !== '');
    }
    return raw;
}

export const customFieldV2FormSchema = z
    .object({
        entity: z.string().min(1, { message: `${MSG}.entity_required` }),
        code: z.string().regex(CUSTOM_FIELD_V2_CODE_PATTERN, {
            message: `${MSG}.code_invalid`,
        }),
        label: z
            .string()
            .trim()
            .min(1, { message: `${MSG}.label_required` })
            .max(150, { message: `${MSG}.label_too_long` }),
        type: z.string().min(1, { message: `${MSG}.type_required` }),
        options: z.array(z.string()),
        required: z.boolean(),
        is_active: z.boolean(),
        sort_order: z
            .string()
            .regex(/^\d{1,5}$/, { message: `${MSG}.sort_order_invalid` })
            .refine((value) => Number(value) <= 65535, {
                message: `${MSG}.sort_order_invalid`,
            }),
        relation_entity: z.string(),
        source_field_code: z.string(),
        target_attribute: z.string(),
        formula: z.string(),
        scale: z.string(),
        has_visibility: z.boolean(),
        visibility_field_code: z.string(),
        visibility_operator: z.enum(CUSTOM_FIELD_VISIBILITY_OPERATORS),
        visibility_value: z.string(),
        min_length: z.string(),
        max_length: z.string(),
        min: z.string(),
        max: z.string(),
        decimal_places: z.string(),
        min_date: z.string(),
        max_date: z.string(),
    })
    .superRefine((data, ctx) => {
        if (data.type === 'select' || data.type === 'multi_select') {
            const values = nonEmptyOptions(data.options);
            if (values.length === 0) {
                ctx.addIssue({
                    code: z.ZodIssueCode.custom,
                    path: ['options'],
                    message:
                        data.type === 'multi_select'
                            ? `${MSG}.options_required_multi_select`
                            : `${MSG}.options_required`,
                });
            }
            if (values.some((value) => value.length > 150)) {
                ctx.addIssue({
                    code: z.ZodIssueCode.custom,
                    path: ['options'],
                    message: `${MSG}.option_too_long`,
                });
            }
        }

        if (data.type === 'relation' && data.relation_entity === '') {
            ctx.addIssue({
                code: z.ZodIssueCode.custom,
                path: ['relation_entity'],
                message: `${MSG}.relation_entity_required`,
            });
        }

        if (data.type === 'lookup') {
            if (data.source_field_code.trim() === '') {
                ctx.addIssue({
                    code: z.ZodIssueCode.custom,
                    path: ['source_field_code'],
                    message: `${MSG}.lookup_source_required`,
                });
            }
            if (data.target_attribute.trim() === '') {
                ctx.addIssue({
                    code: z.ZodIssueCode.custom,
                    path: ['target_attribute'],
                    message: `${MSG}.lookup_attribute_required`,
                });
            }
        }

        if (data.type === 'calculated') {
            if (data.formula.trim() === '') {
                ctx.addIssue({
                    code: z.ZodIssueCode.custom,
                    path: ['formula'],
                    message: `${MSG}.formula_required`,
                });
            }
            if (!/^\d$/.test(data.scale) || Number(data.scale) > 6) {
                ctx.addIssue({
                    code: z.ZodIssueCode.custom,
                    path: ['scale'],
                    message: `${MSG}.formula_scale_invalid`,
                });
            }
        }

        if (data.has_visibility) {
            if (data.visibility_field_code.trim() === '') {
                ctx.addIssue({
                    code: z.ZodIssueCode.custom,
                    path: ['visibility_field_code'],
                    message: `${MSG}.visibility_field_required`,
                });
            }
            const needsValue =
                data.visibility_operator === 'eq' ||
                data.visibility_operator === 'neq' ||
                data.visibility_operator === 'in';
            if (needsValue && data.visibility_value.trim() === '') {
                ctx.addIssue({
                    code: z.ZodIssueCode.custom,
                    path: ['visibility_value'],
                    message: `${MSG}.visibility_value_required`,
                });
            }
        }

        for (const field of NUMERIC_FIELDS) {
            const raw = data[field];
            if (raw !== '' && !/^-?\d+(\.\d+)?$/.test(raw)) {
                ctx.addIssue({
                    code: z.ZodIssueCode.custom,
                    path: [field],
                    message: `${MSG}.number_invalid`,
                });
            }
        }

        if (
            data.min !== '' &&
            data.max !== '' &&
            Number(data.min) > Number(data.max)
        ) {
            ctx.addIssue({
                code: z.ZodIssueCode.custom,
                path: ['max'],
                message: `${MSG}.range_invalid`,
            });
        }
        if (
            data.min_length !== '' &&
            data.max_length !== '' &&
            Number(data.min_length) > Number(data.max_length)
        ) {
            ctx.addIssue({
                code: z.ZodIssueCode.custom,
                path: ['max_length'],
                message: `${MSG}.range_invalid`,
            });
        }
    });

export type CustomFieldV2FormValues = z.infer<typeof customFieldV2FormSchema>;

function stringValue(value: unknown): string {
    return value === undefined || value === null ? '' : String(value);
}

export function getCustomFieldV2FormDefaults(
    entity?: CustomFieldDefinition | null,
): CustomFieldV2FormValues {
    const validation = entity?.validation ?? {};
    const options = entity?.options ?? {};
    const rule = entity?.visibility_rule ?? null;
    const usesOptions =
        entity?.type === 'select' || entity?.type === 'multi_select';

    return {
        entity: entity?.entity ?? '',
        code: entity?.code ?? '',
        label: entity?.label ?? '',
        type: entity?.type ?? 'text',
        options: usesOptions ? (options.values ?? []) : [],
        required: entity?.required ?? false,
        is_active: entity?.is_active ?? true,
        sort_order: stringValue(entity?.sort_order ?? 0),
        relation_entity:
            entity?.type === 'relation' ? stringValue(options.entity) : '',
        source_field_code: stringValue(options.source_field_code),
        target_attribute: stringValue(options.target_attribute),
        formula: stringValue(options.formula),
        scale: stringValue(options.scale ?? 2),
        has_visibility: rule !== null,
        visibility_field_code: rule?.field_code ?? '',
        visibility_operator: rule?.operator ?? 'eq',
        visibility_value: serializeVisibilityValue(rule?.value),
        min_length: stringValue(validation.min_length),
        max_length: stringValue(validation.max_length),
        min: stringValue(validation.min),
        max: stringValue(validation.max),
        decimal_places: stringValue(validation.decimal_places),
        min_date: stringValue(validation.min_date),
        max_date: stringValue(validation.max_date),
    };
}

function buildOptions(
    values: CustomFieldV2FormValues,
): CustomFieldOptions | null {
    switch (values.type) {
        case 'select':
        case 'multi_select':
            return { values: nonEmptyOptions(values.options) };
        case 'relation':
            return { entity: values.relation_entity as CustomFieldEntity };
        case 'lookup':
            return {
                source_field_code: values.source_field_code.trim(),
                target_attribute: values.target_attribute.trim(),
            };
        case 'calculated':
            return {
                formula: values.formula.trim(),
                scale: Number(values.scale),
            };
        default:
            return null;
    }
}

function buildValidation(
    values: CustomFieldV2FormValues,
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

function buildVisibilityRule(
    values: CustomFieldV2FormValues,
): CustomFieldVisibilityRule | null {
    if (!values.has_visibility) {
        return null;
    }

    const rule: CustomFieldVisibilityRule = {
        field_code: values.visibility_field_code.trim(),
        operator: values.visibility_operator,
    };
    const parsed = parseVisibilityValue(
        values.visibility_operator,
        values.visibility_value,
    );
    if (parsed !== undefined) {
        rule.value = parsed;
    }

    return rule;
}

export function buildCustomFieldV2Payload(
    values: CustomFieldV2FormValues,
): CustomFieldDefinitionPayload {
    return {
        entity: values.entity as CustomFieldEntity,
        code: values.code,
        label: values.label.trim(),
        type: values.type as CustomFieldType,
        options: buildOptions(values),
        validation: buildValidation(values),
        visibility_rule: buildVisibilityRule(values),
        required: values.required,
        is_active: values.is_active,
        sort_order: Number(values.sort_order),
    };
}
