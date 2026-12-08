import { SUBSCRIPTION_BILLING_INTERVALS } from '@/types/subscription';
import * as z from 'zod';

const DATE_PATTERN = /^\d{4}-\d{2}-\d{2}$/;
const MONEY_PATTERN = /^\d{1,13}(\.\d{1,2})?$/;
const QUANTITY_PATTERN = /^\d{1,10}(\.\d{1,2})?$/;

const isIntInRange = (value: string, min: number, max: number) => {
    const parsed = Number(value);
    return Number.isInteger(parsed) && parsed >= min && parsed <= max;
};

const isPositiveQuantity = (value: string) => Number(value) > 0;

export const subscriptionPlanFormSchema = z.object({
    product_id: z
        .string()
        .min(1, { message: 'validation.subscription_plan.product_required' }),
    name: z
        .string()
        .trim()
        .min(1, { message: 'validation.subscription_plan.name_required' })
        .max(255),
    code: z
        .string()
        .trim()
        .max(40)
        .regex(/^([A-Za-z0-9][A-Za-z0-9._-]*)?$/, {
            message: 'validation.subscription_plan.code_invalid',
        }),
    billing_interval: z.enum(SUBSCRIPTION_BILLING_INTERVALS, {
        message: 'validation.subscription_plan.interval_required',
    }),
    billing_interval_count: z
        .string()
        .regex(/^\d{1,3}$/, {
            message: 'validation.subscription_plan.interval_count_invalid',
        })
        .refine((value) => isIntInRange(value, 1, 120), {
            message: 'validation.subscription_plan.interval_count_invalid',
        }),
    price: z.string().regex(MONEY_PATTERN, {
        message: 'validation.subscription_plan.price_invalid',
    }),
    setup_fee: z.string().regex(MONEY_PATTERN, {
        message: 'validation.subscription_plan.price_invalid',
    }),
    trial_days: z
        .string()
        .regex(/^\d{1,4}$/, {
            message: 'validation.subscription_plan.trial_days_invalid',
        })
        .refine((value) => isIntInRange(value, 0, 3650), {
            message: 'validation.subscription_plan.trial_days_invalid',
        }),
    currency_id: z.string().optional().nullable(),
    tax_group_id: z.string().optional().nullable(),
    revenue_account_id: z.string().optional().nullable(),
    is_proratable: z.boolean(),
    is_active: z.boolean(),
});

export type SubscriptionPlanFormData = z.infer<
    typeof subscriptionPlanFormSchema
>;

const subscriptionBaseSchema = z.object({
    branch_id: z.string().optional().nullable(),
    customer_id: z
        .string()
        .min(1, { message: 'validation.subscription.customer_required' }),
    subscription_plan_id: z
        .string()
        .min(1, { message: 'validation.subscription.plan_required' }),
    quantity: z
        .string()
        .regex(QUANTITY_PATTERN, {
            message: 'validation.subscription.quantity_invalid',
        })
        .refine(isPositiveQuantity, {
            message: 'validation.subscription.quantity_invalid',
        }),
    start_date: z.string().regex(DATE_PATTERN, {
        message: 'validation.subscription.start_date_required',
    }),
    status: z.enum(['draft', 'trial']),
    auto_post_invoice: z.boolean(),
    recognize_deferred_revenue: z.boolean(),
    notes: z.string().max(2000, {
        message: 'validation.subscription.notes_too_long',
    }),
});

/** `requireBranch` = pengguna global (tanpa cabang terkunci): cabang wajib dipilih. */
export function createSubscriptionFormSchema(requireBranch: boolean) {
    return subscriptionBaseSchema.superRefine((data, ctx) => {
        if (!requireBranch) {
            return;
        }

        const branchId = Number(data.branch_id);
        if (!data.branch_id || !Number.isInteger(branchId) || branchId < 1) {
            ctx.addIssue({
                code: 'custom',
                path: ['branch_id'],
                message: 'validation.subscription.branch_required',
            });
        }
    });
}

export type SubscriptionFormData = z.infer<typeof subscriptionBaseSchema>;

export const changePlanFormSchema = z.object({
    subscription_plan_id: z
        .string()
        .min(1, { message: 'validation.subscription.plan_required' }),
    quantity: z
        .string()
        .regex(/^(\d{1,10}(\.\d{1,2})?)?$/, {
            message: 'validation.subscription.quantity_invalid',
        })
        .refine((value) => value === '' || isPositiveQuantity(value), {
            message: 'validation.subscription.quantity_invalid',
        }),
    effective_date: z.string().regex(DATE_PATTERN, {
        message: 'validation.subscription.effective_date_required',
    }),
});

export type ChangePlanFormData = z.infer<typeof changePlanFormSchema>;
