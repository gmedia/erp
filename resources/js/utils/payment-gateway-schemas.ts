import { z } from 'zod';

const MSG = 'validation.payment_gateways';

const optionalDecimal = z
    .string()
    .trim()
    .refine((value) => value === '' || /^\d{1,12}(\.\d{1,6})?$/.test(value), {
        message: `${MSG}.fee_invalid`,
    });

export const paymentGatewayFormSchema = z.object({
    driver: z.string().min(1, { message: `${MSG}.driver_required` }),
    display_label: z
        .string()
        .trim()
        .min(1, { message: `${MSG}.label_required` })
        .max(100, { message: `${MSG}.label_max` }),
    is_active: z.boolean(),
    is_sandbox: z.boolean(),
    fee_bearing_mode: z.enum(['merchant', 'customer']),
    credentials: z.record(z.string(), z.string().optional()),
    webhook_secret: z
        .string()
        .refine((value) => value === '' || value.length >= 8, {
            message: `${MSG}.secret_min`,
        }),
    enabled_channels: z
        .array(z.string())
        .min(1, { message: `${MSG}.channels_required` }),
    flat_fees: z.record(z.string(), optionalDecimal.optional()),
    percent_fees: z.record(z.string(), optionalDecimal.optional()),
    clearing_account_id: z
        .string()
        .min(1, { message: `${MSG}.account_required` }),
    settlement_bank_account_id: z
        .string()
        .min(1, { message: `${MSG}.settlement_required` }),
    fee_expense_account_id: z
        .string()
        .min(1, { message: `${MSG}.account_required` }),
});
