import { z } from 'zod';

const MSG = 'validation.webhook_api';

const nameSchema = z
    .string()
    .trim()
    .min(1, { message: `${MSG}.name_required` })
    .max(120, { message: `${MSG}.name_max` });

export const apiKeyFormSchema = z.object({
    name: nameSchema,
    company_id: z.string(),
    branch_id: z.string(),
    scopes: z.array(z.string()).min(1, { message: `${MSG}.scopes_required` }),
    allowed_fields: z.record(z.string(), z.array(z.string())),
    allowed_ips: z.string(),
    rate_limit_per_minute: z
        .string()
        .regex(/^[1-9]\d{0,3}$/, { message: `${MSG}.rate_limit_invalid` })
        .refine((value) => Number(value) <= 600, {
            message: `${MSG}.rate_limit_invalid`,
        }),
    expires_at: z.string(),
});

export const webhookFormSchema = z.object({
    name: nameSchema,
    url: z
        .string()
        .trim()
        .min(1, { message: `${MSG}.url_required` })
        .max(500, { message: `${MSG}.url_max` })
        .regex(/^https:\/\/\S+$/i, { message: `${MSG}.url_https` }),
    company_id: z.string(),
    branch_id: z.string(),
    events: z.array(z.string()).min(1, { message: `${MSG}.events_required` }),
    is_active: z.boolean(),
});
