export const MPM_BASE_SUBTOTALS = [
    'operating_profit',
    'profit_before_financing_and_income_tax',
    'net_profit',
] as const;

export type MpmBaseSubtotal = (typeof MPM_BASE_SUBTOTALS)[number];

export const MPM_SIGNS = ['add', 'subtract'] as const;

export type MpmSign = (typeof MPM_SIGNS)[number];

export interface MpmAdjustmentDefinition {
    label: string;
    sign: MpmSign;
    account_codes: string[];
}

export interface MpmDefinition {
    id: number;
    ulid: string;
    company_id: number;
    code: string;
    name: string;
    description: string | null;
    base_subtotal: MpmBaseSubtotal;
    adjustments: MpmAdjustmentDefinition[];
    is_active: boolean;
    sort_order: number;
}

export interface MpmReconciledAdjustment extends MpmAdjustmentDefinition {
    raw_amount: string;
    comparison_raw_amount: string;
    signed_amount: string;
    comparison_signed_amount: string;
    change_signed_amount: string;
    change_percentage_signed_amount: number;
}

export interface Psak118MpmMeasure {
    id: number;
    ulid: string;
    code: string;
    name: string;
    description: string | null;
    base_subtotal: MpmBaseSubtotal;
    base_amount: string;
    comparison_base_amount: string;
    change_base_amount: string;
    change_percentage_base_amount: number;
    adjustments_total: string;
    comparison_adjustments_total: string;
    change_adjustments_total: string;
    change_percentage_adjustments_total: number;
    mpm_amount: string;
    comparison_mpm_amount: string;
    change_mpm_amount: string;
    change_percentage_mpm_amount: number;
    adjustments: MpmReconciledAdjustment[];
}

export interface MpmAccountOption {
    code: string;
    name: string;
    type: 'revenue' | 'expense';
}

export interface MpmDraft {
    code: string;
    name: string;
    description: string;
    base_subtotal: MpmBaseSubtotal;
    is_active: boolean;
    sort_order: string;
    adjustments: MpmAdjustmentDefinition[];
}

export interface MpmValidationError {
    field: string;
    messageKey: string;
}

const CODE_PATTERN = /^[A-Za-z0-9_-]+$/;

export function emptyAdjustmentDraft(): MpmAdjustmentDefinition {
    return {
        label: '',
        sign: 'subtract',
        account_codes: [],
    };
}

export function emptyMpmDraft(): MpmDraft {
    return {
        code: '',
        name: '',
        description: '',
        base_subtotal: 'operating_profit',
        is_active: true,
        sort_order: '0',
        adjustments: [emptyAdjustmentDraft()],
    };
}

export function mpmToDraft(measure: MpmDefinition): MpmDraft {
    return {
        code: measure.code,
        name: measure.name,
        description: measure.description ?? '',
        base_subtotal: measure.base_subtotal,
        is_active: measure.is_active,
        sort_order: String(measure.sort_order ?? 0),
        adjustments:
            measure.adjustments.length > 0
                ? measure.adjustments.map((item) => ({
                      label: item.label,
                      sign: item.sign,
                      account_codes: [...item.account_codes],
                  }))
                : [emptyAdjustmentDraft()],
    };
}

export function uniqueAccountCodes(codes: readonly string[]): string[] {
    const seen = new Set<string>();
    const result: string[] = [];

    for (const rawCode of codes) {
        const code = rawCode.trim();
        if (code !== '' && !seen.has(code)) {
            seen.add(code);
            result.push(code);
        }
    }

    return result;
}

export function toggleAccountCode(
    codes: readonly string[],
    target: string,
): string[] {
    const normalized = target.trim();
    if (normalized === '') {
        return [...codes];
    }

    if (codes.includes(normalized)) {
        return codes.filter((code) => code !== normalized);
    }

    return uniqueAccountCodes([...codes, normalized]);
}

export function validateMpmDraft(draft: MpmDraft): MpmValidationError[] {
    const errors: MpmValidationError[] = [];
    const code = draft.code.trim();
    const name = draft.name.trim();

    if (code === '') {
        errors.push({
            field: 'code',
            messageKey: 'psak118.mpm.validation.code_required',
        });
    } else if (!CODE_PATTERN.test(code)) {
        errors.push({
            field: 'code',
            messageKey: 'psak118.mpm.validation.code_format',
        });
    }

    if (name === '') {
        errors.push({
            field: 'name',
            messageKey: 'psak118.mpm.validation.name_required',
        });
    }

    if (draft.adjustments.length === 0) {
        errors.push({
            field: 'adjustments',
            messageKey: 'psak118.mpm.validation.adjustment_required',
        });
        return errors;
    }

    draft.adjustments.forEach((adjustment, index) => {
        if (adjustment.label.trim() === '') {
            errors.push({
                field: `adjustments.${index}.label`,
                messageKey: 'psak118.mpm.validation.adjustment_label_required',
            });
        }

        if (uniqueAccountCodes(adjustment.account_codes).length === 0) {
            errors.push({
                field: `adjustments.${index}.account_codes`,
                messageKey:
                    'psak118.mpm.validation.adjustment_accounts_required',
            });
        }
    });

    return errors;
}

export function buildMpmPayload(draft: MpmDraft) {
    const parsedSortOrder = Number.parseInt(draft.sort_order, 10);
    const description = draft.description.trim();

    return {
        code: draft.code.trim(),
        name: draft.name.trim(),
        description: description === '' ? null : description,
        base_subtotal: draft.base_subtotal,
        is_active: draft.is_active,
        sort_order:
            Number.isFinite(parsedSortOrder) && parsedSortOrder >= 0
                ? parsedSortOrder
                : 0,
        adjustments: draft.adjustments.map((adjustment) => ({
            label: adjustment.label.trim(),
            sign: adjustment.sign,
            account_codes: uniqueAccountCodes(adjustment.account_codes),
        })),
    };
}

export function adjustmentSignPrefix(sign: MpmSign): string {
    return sign === 'subtract' ? '−' : '+';
}

export function isNegativeDecimalString(value: string): boolean {
    const parsed = Number.parseFloat(value);
    return Number.isFinite(parsed) && parsed < 0;
}
