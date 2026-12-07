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

const dateRequired = z
    .string()
    .min(1, { message: 'validation.treasury.date_required' });

/** Kurs: desimal polos hingga 6 desimal (sinkron dengan backend, tanpa notasi ilmiah). */
const rateString = z
    .string()
    .regex(/^\d{1,12}(\.\d{1,6})?$/, {
        message: 'validation.treasury.rate_format',
    })
    .refine((value) => Number(value) > 0, {
        message: 'validation.treasury.rate_format',
    })
    .or(z.literal(''));

/** Karyawan wajib dipilih kecuali untuk formulir ESS (diisi backend dari profil login). */
const employeeField = (requireEmployee: boolean) =>
    requireEmployee
        ? z
              .string()
              .min(1, { message: 'validation.treasury.employee_required' })
        : z.string();

export const createCashAdvanceFormSchema = (requireEmployee: boolean) =>
    z
        .object({
            employee_id: employeeField(requireEmployee),
            request_date: dateRequired,
            needed_date: z.string().or(z.literal('')),
            currency: z.string().length(3),
            exchange_rate: rateString,
            amount: moneyString(true),
            purpose: z
                .string()
                .min(1, { message: 'validation.treasury.purpose_required' })
                .max(2000),
        })
        .refine(
            (values) =>
                values.needed_date === '' ||
                values.needed_date >= values.request_date,
            {
                message: 'validation.treasury.needed_date_before_request',
                path: ['needed_date'],
            },
        );

/** Pencairan uang muka: hanya akun pembayaran (kas/bank). */
export const cashAdvanceDisburseSchema = z.object({
    payment_account_id: z.string().min(1, {
        message: 'validation.treasury.payment_account_required',
    }),
});

/** Pengembalian sisa & pembayaran klaim: kurs R2 wajib eksplisit dan tanggal jurnal. */
const settlementRateShape = {
    exchange_rate: rateString.refine((value) => value !== '', {
        message: 'validation.treasury.rate_required',
    }),
    entry_date: dateRequired,
};

export const cashAdvanceReturnExcessSchema = z.object({
    amount: moneyString(true),
    ...settlementRateShape,
});

export const expenseClaimPaySchema = z.object({
    bank_account_id: z.string().min(1, {
        message: 'validation.treasury.bank_account_required',
    }),
    ...settlementRateShape,
});

const expenseClaimLineSchema = z
    .object({
        expense_category_id: z.string().min(1, {
            message: 'validation.treasury.category_required',
        }),
        expense_date: dateRequired,
        description: z
            .string()
            .min(1, { message: 'validation.treasury.description_required' })
            .max(255),
        amount: moneyString(true),
        requires_receipt: z.boolean(),
        receipt_upload: z
            .object({
                uploadId: z.string(),
                fileName: z.string(),
                fileSize: z.number(),
                mimeType: z.string().nullable(),
            })
            .nullable(),
    })
    .refine((line) => !line.requires_receipt || line.receipt_upload !== null, {
        message: 'validation.treasury.receipt_required',
        path: ['receipt_upload'],
    });

export const createExpenseClaimFormSchema = (requireEmployee: boolean) =>
    z.object({
        employee_id: employeeField(requireEmployee),
        cash_advance_id: z.string().or(z.literal('')),
        claim_date: dateRequired,
        currency: z.string().length(3),
        exchange_rate: rateString,
        notes: z.string().max(2000),
        lines: z
            .array(expenseClaimLineSchema)
            .min(1, { message: 'validation.treasury.lines_min' }),
    });
