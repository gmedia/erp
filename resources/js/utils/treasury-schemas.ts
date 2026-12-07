import { z } from 'zod';

/** Nominal uang: angka positif dengan maksimal 2 desimal (sinkron dengan backend). */
const moneyString = (required: boolean) => {
    const base = z
        .string()
        .regex(/^\d{1,13}(\.\d{1,2})?$/, {
            message: 'validation.treasury.money_format',
        })
        .refine((value) => Number(value) > 0, {
            message: 'validation.treasury.money_format',
        });

    return required
        ? z
              .string()
              .min(1, { message: 'validation.treasury.amount_required' })
              .pipe(base)
        : base.or(z.literal(''));
};

export const expenseCategoryFormSchema = z.object({
    code: z
        .string()
        .min(1, { message: 'validation.treasury.code_required' })
        .max(32),
    name: z
        .string()
        .min(1, { message: 'validation.treasury.name_required' })
        .max(120),
    default_account_id: z.string().or(z.literal('')),
    requires_receipt: z.boolean(),
    max_amount_per_claim: moneyString(false),
    is_active: z.boolean(),
});

export const pettyCashFundFormSchema = z.object({
    code: z
        .string()
        .min(1, { message: 'validation.treasury.code_required' })
        .max(32),
    name: z
        .string()
        .min(1, { message: 'validation.treasury.name_required' })
        .max(120),
    branch_id: z.string().min(1, {
        message: 'validation.treasury.branch_required',
    }),
    gl_account_id: z.string().min(1, {
        message: 'validation.treasury.gl_account_required',
    }),
    custodian_employee_id: z.string().or(z.literal('')),
    imprest_limit: moneyString(true),
    is_active: z.boolean(),
});

export const pettyCashTransactionFormSchema = z.object({
    petty_cash_fund_id: z.string().min(1, {
        message: 'validation.treasury.fund_required',
    }),
    type: z.enum(['opening', 'disbursement', 'replenishment', 'return'], {
        message: 'validation.treasury.type_required',
    }),
    transaction_date: z
        .string()
        .min(1, { message: 'validation.treasury.date_required' }),
    amount: moneyString(true),
    description: z
        .string()
        .min(1, { message: 'validation.treasury.description_required' })
        .max(2000),
    expense_category_id: z.string().or(z.literal('')),
    counterpart_account_id: z.string().or(z.literal('')),
    receipt_upload_id: z.string().or(z.literal('')),
});
