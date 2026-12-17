import {
    CUSTOM_FIELD_VISIBILITY_OPERATORS,
    type CustomFieldDefinition,
    type CustomFieldDefinitionPayload,
    type CustomFieldEntity,
    type CustomFieldOptions,
    type CustomFieldType,
    type CustomFieldVisibilityOperator,
    type CustomFieldVisibilityRule,
} from '@/types/custom-field';
import { buildCustomFieldValidation } from '@/utils/custom-field-form';
import {
    CUSTOM_FIELD_CODE_PATTERN,
    customFieldFormSchema,
} from '@/utils/custom-field-schemas';
import { z } from 'zod';

const MSG = 'validation.custom_fields';

export const CUSTOM_FIELD_V2_CODE_PATTERN = CUSTOM_FIELD_CODE_PATTERN;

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

function addIssue(ctx: z.RefinementCtx, path: string[], message: string): void {
    ctx.addIssue({ code: z.ZodIssueCode.custom, path, message });
}

export const customFieldV2FormSchema = customFieldFormSchema
    .extend({
        source_field_code: z.string(),
        target_attribute: z.string(),
        formula: z.string(),
        scale: z.string(),
        has_visibility: z.boolean(),
        visibility_field_code: z.string(),
        visibility_operator: z.enum(CUSTOM_FIELD_VISIBILITY_OPERATORS),
        visibility_value: z.string(),
    })
    .superRefine((data, ctx) => {
        if (data.type === 'multi_select') {
            const values = nonEmptyOptions(data.options);
            if (values.length === 0) {
                addIssue(
                    ctx,
                    ['options'],
                    `${MSG}.options_required_multi_select`,
                );
            }
            if (values.some((value) => value.length > 150)) {
                addIssue(ctx, ['options'], `${MSG}.option_too_long`);
            }
        }

        if (data.type === 'lookup') {
            if (data.source_field_code.trim() === '') {
                addIssue(
                    ctx,
                    ['source_field_code'],
                    `${MSG}.lookup_source_required`,
                );
            }
            if (data.target_attribute.trim() === '') {
                addIssue(
                    ctx,
                    ['target_attribute'],
                    `${MSG}.lookup_attribute_required`,
                );
            }
        }

        if (data.type === 'calculated') {
            if (data.formula.trim() === '') {
                addIssue(ctx, ['formula'], `${MSG}.formula_required`);
            }
            if (!/^\d$/.test(data.scale) || Number(data.scale) > 6) {
                addIssue(ctx, ['scale'], `${MSG}.formula_scale_invalid`);
            }
        }

        if (data.has_visibility) {
            if (data.visibility_field_code.trim() === '') {
                addIssue(
                    ctx,
                    ['visibility_field_code'],
                    `${MSG}.visibility_field_required`,
                );
            }
            const needsValue =
                data.visibility_operator === 'eq' ||
                data.visibility_operator === 'neq' ||
                data.visibility_operator === 'in';
            if (needsValue && data.visibility_value.trim() === '') {
                addIssue(
                    ctx,
                    ['visibility_value'],
                    `${MSG}.visibility_value_required`,
                );
            }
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
        validation: buildCustomFieldValidation(values),
        visibility_rule: buildVisibilityRule(values),
        required: values.required,
        is_active: values.is_active,
        sort_order: Number(values.sort_order),
    };
}
