import type {
    CustomFieldDefinition,
    CustomFieldVisibilityRule,
} from '@/types/custom-field';

function comparableValue(value: unknown): unknown {
    if (value === null || value === undefined) {
        return null;
    }
    if (typeof value === 'boolean' || typeof value === 'number') {
        return value;
    }
    if (Array.isArray(value)) {
        return value;
    }
    if (typeof value === 'string') {
        const trimmed = value.trim();
        if (trimmed === '') {
            return null;
        }
        if (trimmed === 'true') {
            return true;
        }
        if (trimmed === 'false') {
            return false;
        }
        return trimmed;
    }
    return null;
}

function valuesEqual(actual: unknown, expected: unknown): boolean {
    if (typeof actual === 'boolean' || typeof expected === 'boolean') {
        return comparableValue(actual) === comparableValue(expected);
    }
    if (
        actual === null ||
        actual === undefined ||
        expected === null ||
        expected === undefined
    ) {
        return (actual ?? null) === (expected ?? null);
    }
    if (Array.isArray(actual) || Array.isArray(expected)) {
        return JSON.stringify(actual) === JSON.stringify(expected);
    }
    return String(actual) === String(expected);
}

function valueInList(actual: unknown, expected: unknown[]): boolean {
    if (Array.isArray(actual)) {
        return actual.some((item) =>
            expected.some((candidate) => valuesEqual(item, candidate)),
        );
    }
    return expected.some((candidate) => valuesEqual(actual, candidate));
}

function isTruthy(value: unknown): boolean {
    if (
        value === null ||
        value === undefined ||
        value === false ||
        value === '' ||
        value === 0 ||
        value === '0'
    ) {
        return false;
    }
    if (Array.isArray(value)) {
        return value.length > 0;
    }
    return true;
}

export function evaluateVisibilityRule(
    rule: CustomFieldVisibilityRule | null | undefined,
    values: Record<string, unknown>,
): boolean {
    if (!rule) {
        return true;
    }

    const actual = values[rule.field_code];
    const expected = rule.value ?? null;

    switch (rule.operator) {
        case 'eq':
            return valuesEqual(actual, expected);
        case 'neq':
            return !valuesEqual(actual, expected);
        case 'in':
            return Array.isArray(expected) && valueInList(actual, expected);
        case 'truthy':
            return isTruthy(actual);
        case 'falsy':
            return !isTruthy(actual);
        default:
            return true;
    }
}

export function isCustomFieldVisible(
    definition: CustomFieldDefinition,
    values: Record<string, unknown>,
): boolean {
    return evaluateVisibilityRule(definition.visibility_rule, values);
}

export function filterVisibleDefinitions(
    definitions: CustomFieldDefinition[],
    values: Record<string, unknown>,
): CustomFieldDefinition[] {
    return definitions.filter((definition) =>
        isCustomFieldVisible(definition, values),
    );
}
