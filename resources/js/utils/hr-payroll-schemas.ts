import { z } from 'zod';

/** Nominal uang non-negatif, maksimal 2 desimal (sinkron dengan backend `^\d{1,13}(\.\d{1,2})?$`). */
const moneyField = z
    .string()
    .min(1, { message: 'validation.hr_payroll.amount_required' })
    .regex(/^\d{1,13}(\.\d{1,2})?$/, {
        message: 'validation.hr_payroll.money_format',
    });

const dateField = z
    .string()
    .min(1, { message: 'validation.hr_payroll.date_required' });

export const payrollComponentFormSchema = z.object({
    code: z
        .string()
        .min(1, { message: 'validation.hr_payroll.code_required' })
        .max(40)
        .regex(/^[A-Z][A-Z0-9_]*$/, {
            message: 'validation.hr_payroll.code_format',
        }),
    name: z
        .string()
        .min(1, { message: 'validation.hr_payroll.name_required' })
        .max(120),
    type: z.string().min(1, { message: 'validation.hr_payroll.type_required' }),
    calculation_type: z
        .string()
        .min(1, { message: 'validation.hr_payroll.calculation_required' }),
    is_taxable: z.boolean(),
    is_bpjs_kesehatan_base: z.boolean(),
    is_bpjs_ketenagakerjaan_base: z.boolean(),
    is_fixed_allowance: z.boolean(),
    sort_order: z.string().regex(/^\d{1,5}$/, {
        message: 'validation.hr_payroll.sort_order_format',
    }),
    is_active: z.boolean(),
});

export const employeeSalaryComponentFormSchema = z.object({
    employee_id: z.string().min(1, {
        message: 'validation.hr_payroll.employee_required',
    }),
    payroll_component_id: z.string().min(1, {
        message: 'validation.hr_payroll.component_required',
    }),
    amount: moneyField,
    effective_from: dateField,
    effective_to: z.string().or(z.literal('')),
    is_active: z.boolean(),
    notes: z.string().max(255),
});

export const payrollRunPaySchema = z.object({
    payment_date: dateField,
    bank_account_id: z.string().min(1, {
        message: 'validation.hr_payroll.bank_account_required',
    }),
});

export const payrollRunReverseSchema = z.object({
    reversal_date: dateField,
    reason: z
        .string()
        .trim()
        .min(3, { message: 'validation.hr_payroll.reason_required' })
        .max(1000),
});

export const payrollRunFormSchema = z.object({
    branch_id: z.string().min(1, {
        message: 'validation.hr_payroll.branch_required',
    }),
    period_year: z.string().regex(/^(20\d{2}|2100)$/, {
        message: 'validation.hr_payroll.year_format',
    }),
    period_month: z.string().regex(/^([1-9]|1[0-2])$/, {
        message: 'validation.hr_payroll.month_format',
    }),
    run_type: z
        .string()
        .min(1, { message: 'validation.hr_payroll.run_type_required' }),
    holiday_date: z.string(),
    notes: z.string().max(2000),
});

const optionalMoney = z.string().regex(/^(\d{1,16}(\.\d{1,2})?)?$/, {
    message: 'validation.hr_payroll.money_format',
});

export const taxSimulationFormSchema = z
    .object({
        mode: z.string().min(1),
        as_of_date: dateField,
        ptkp_code: z
            .string()
            .min(1, { message: 'validation.hr_payroll.ptkp_required' }),
        method: z.string().min(1),
        taxable_gross: optionalMoney,
        ytd_taxable_gross: optionalMoney,
        ytd_employee_jht_jp: optionalMoney,
        ytd_pph21_paid: optionalMoney,
        months_worked: z.string(),
        bpjs_wage: optionalMoney,
    })
    .superRefine((value, ctx) => {
        const required =
            value.mode === 'december'
                ? ([
                      'ytd_taxable_gross',
                      'ytd_employee_jht_jp',
                      'ytd_pph21_paid',
                  ] as const)
                : (['taxable_gross'] as const);

        required.forEach((field) => {
            if (value[field] === '') {
                ctx.addIssue({
                    code: 'custom',
                    path: [field],
                    message: 'validation.hr_payroll.amount_required',
                });
            }
        });

        if (
            value.mode === 'december' &&
            !/^([1-9]|1[0-2])$/.test(value.months_worked)
        ) {
            ctx.addIssue({
                code: 'custom',
                path: ['months_worked'],
                message: 'validation.hr_payroll.months_worked_format',
            });
        }
    });
