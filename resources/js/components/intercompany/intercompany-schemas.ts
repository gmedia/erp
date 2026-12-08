import * as z from 'zod';
import {
    INTERCOMPANY_RULE_TYPES,
    INTERCOMPANY_TYPES,
} from './intercompany-helpers';

const DATE_PATTERN = /^\d{4}-\d{2}-\d{2}$/;
const MONEY_PATTERN = /^\d{1,13}(\.\d{1,2})?$/;
const ACCOUNT_CODE_PATTERN = /^[A-Za-z0-9.-]+$/;

export const intercompanyTransactionFormSchema = z
    .object({
        source_company_id: z
            .string()
            .min(1, { message: 'validation.intercompany.source_required' }),
        target_company_id: z
            .string()
            .min(1, { message: 'validation.intercompany.target_required' }),
        transaction_type: z.enum(INTERCOMPANY_TYPES, {
            message: 'validation.intercompany.type_required',
        }),
        transaction_date: z.string().regex(DATE_PATTERN, {
            message: 'validation.intercompany.date_required',
        }),
        currency_id: z
            .string()
            .min(1, { message: 'validation.intercompany.currency_required' }),
        amount: z
            .string()
            .regex(MONEY_PATTERN, {
                message: 'validation.intercompany.amount_invalid',
            })
            .refine((value) => Number(value) > 0, {
                message: 'validation.intercompany.amount_invalid',
            }),
        source_counterpart_account_id: z.string().optional().nullable(),
        target_counterpart_account_id: z.string().optional().nullable(),
        reference: z.string().trim().max(120).optional().nullable(),
        description: z.string().trim().max(2000).optional().nullable(),
    })
    .superRefine((data, ctx) => {
        if (
            data.source_company_id &&
            data.source_company_id === data.target_company_id
        ) {
            ctx.addIssue({
                code: 'custom',
                path: ['target_company_id'],
                message: 'validation.intercompany.same_company',
            });
        }

        if (
            data.transaction_type === 'loan' ||
            data.transaction_type === 'transfer'
        ) {
            for (const path of [
                'source_counterpart_account_id',
                'target_counterpart_account_id',
            ] as const) {
                if (!data[path]) {
                    ctx.addIssue({
                        code: 'custom',
                        path: [path],
                        message: 'validation.intercompany.counterpart_required',
                    });
                }
            }
        }
    });

export type IntercompanyTransactionFormData = z.infer<
    typeof intercompanyTransactionFormSchema
>;

export const intercompanyReverseSchema = z.object({
    reversal_date: z.string().regex(DATE_PATTERN, {
        message: 'validation.intercompany.date_required',
    }),
    reason: z
        .string()
        .trim()
        .min(1, { message: 'validation.intercompany.reason_required' })
        .max(2000),
});

export type IntercompanyReverseFormData = z.infer<
    typeof intercompanyReverseSchema
>;

export const intercompanyRuleFormSchema = z.object({
    name: z
        .string()
        .trim()
        .min(1, { message: 'validation.intercompany.name_required' })
        .max(120),
    rule_type: z.enum(INTERCOMPANY_RULE_TYPES, {
        message: 'validation.intercompany.rule_type_required',
    }),
    source_account_code: z
        .string()
        .trim()
        .min(1, { message: 'validation.intercompany.account_code_invalid' })
        .max(30)
        .regex(ACCOUNT_CODE_PATTERN, {
            message: 'validation.intercompany.account_code_invalid',
        }),
    target_account_code: z
        .string()
        .trim()
        .min(1, { message: 'validation.intercompany.account_code_invalid' })
        .max(30)
        .regex(ACCOUNT_CODE_PATTERN, {
            message: 'validation.intercompany.account_code_invalid',
        }),
    is_active: z.boolean(),
    notes: z.string().trim().max(2000).optional().nullable(),
});

export type IntercompanyRuleFormData = z.infer<
    typeof intercompanyRuleFormSchema
>;
