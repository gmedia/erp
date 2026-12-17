/** Sumber kebenaran: App\Models\CustomFieldDefinition (T6A-PR1, #1413; v2 #1637). */
export const CUSTOM_FIELD_TYPES = [
    'text',
    'number',
    'decimal',
    'date',
    'boolean',
    'select',
    'relation',
    'multi_select',
    'lookup',
    'calculated',
] as const;

export type CustomFieldType = (typeof CUSTOM_FIELD_TYPES)[number];

export const CUSTOM_FIELD_ENTITIES = [
    'customers',
    'suppliers',
    'products',
    'employees',
    'assets',
    'goods_receipts',
    'delivery_orders',
    'purchase_orders',
    'sales_orders',
    'customer_invoices',
    'supplier_bills',
    'projects',
    'production_orders',
    'crm_leads',
    'journal_entries',
] as const;

export type CustomFieldEntity = (typeof CUSTOM_FIELD_ENTITIES)[number];

export const CUSTOM_FIELD_VALIDATION_KEYS: Partial<
    Record<CustomFieldType, readonly string[]>
> = {
    text: ['min_length', 'max_length'],
    number: ['min', 'max'],
    decimal: ['min', 'max', 'decimal_places'],
    date: ['min_date', 'max_date'],
};

export const CUSTOM_FIELD_VISIBILITY_OPERATORS = [
    'eq',
    'neq',
    'in',
    'truthy',
    'falsy',
] as const;

export type CustomFieldVisibilityOperator =
    (typeof CUSTOM_FIELD_VISIBILITY_OPERATORS)[number];

export interface CustomFieldOptions {
    values?: string[];
    entity?: CustomFieldEntity;
    source_field_code?: string;
    target_attribute?: string;
    formula?: string;
    scale?: number;
}

export interface CustomFieldValidation {
    min_length?: number;
    max_length?: number;
    min?: number;
    max?: number;
    decimal_places?: number;
    min_date?: string;
    max_date?: string;
}

export interface CustomFieldVisibilityRule {
    field_code: string;
    operator: CustomFieldVisibilityOperator;
    value?: string | number | boolean | string[] | null;
}

export interface CustomFieldDefinition {
    id: number;
    ulid: string;
    company_id: number;
    entity: CustomFieldEntity;
    code: string;
    label: string;
    type: CustomFieldType;
    options: CustomFieldOptions | null;
    validation: CustomFieldValidation | null;
    visibility_rule: CustomFieldVisibilityRule | null;
    required: boolean;
    is_active: boolean;
    sort_order: number;
    created_at: string | null;
    updated_at: string | null;
}

export interface CustomFieldDefinitionPayload {
    entity: CustomFieldEntity;
    code: string;
    label: string;
    type: CustomFieldType;
    options?: CustomFieldOptions | null;
    validation?: CustomFieldValidation | null;
    visibility_rule?: CustomFieldVisibilityRule | null;
    required: boolean;
    is_active: boolean;
    sort_order: number;
}
