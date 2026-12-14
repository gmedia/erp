import { z } from 'zod';

const MSG = 'validation.custom_fields';

export const CUSTOM_FIELD_CODE_PATTERN = /^[a-z][a-z0-9_]{1,59}$/;

export const customFieldFormSchema = z
    .object({
        entity: z.string().min(1, { message: `${MSG}.entity_required` }),
        code: z.string().regex(CUSTOM_FIELD_CODE_PATTERN, {
            message: `${MSG}.code_invalid`,
        }),
        label: z
            .string()
            .trim()
            .min(1, { message: `${MSG}.label_required` })
            .max(150, { message: `${MSG}.label_too_long` }),
        type: z.string().min(1, { message: `${MSG}.type_required` }),
        options: z.array(z.string()),
        required: z.boolean(),
        is_active: z.boolean(),
        sort_order: z
            .string()
            .regex(/^\d{1,5}$/, { message: `${MSG}.sort_order_invalid` })
            .refine((value) => Number(value) <= 65535, {
                message: `${MSG}.sort_order_invalid`,
            }),
        relation_entity: z.string(),
        min_length: z.string(),
        max_length: z.string(),
        min: z.string(),
        max: z.string(),
        decimal_places: z.string(),
        min_date: z.string(),
        max_date: z.string(),
    })
    .superRefine((data, ctx) => {
        if (data.type === 'select') {
            const values = data.options
                .map((value) => value.trim())
                .filter((value) => value !== '');
            if (values.length === 0) {
                ctx.addIssue({
                    code: z.ZodIssueCode.custom,
                    path: ['options'],
                    message: `${MSG}.options_required`,
                });
            }
            if (values.some((value) => value.length > 150)) {
                ctx.addIssue({
                    code: z.ZodIssueCode.custom,
                    path: ['options'],
                    message: `${MSG}.option_too_long`,
                });
            }
        }

        if (data.type === 'relation' && data.relation_entity === '') {
            ctx.addIssue({
                code: z.ZodIssueCode.custom,
                path: ['relation_entity'],
                message: `${MSG}.relation_entity_required`,
            });
        }

        const numericFields = [
            'min_length',
            'max_length',
            'min',
            'max',
            'decimal_places',
        ] as const;
        for (const field of numericFields) {
            const raw = data[field];
            if (raw !== '' && !/^-?\d+(\.\d+)?$/.test(raw)) {
                ctx.addIssue({
                    code: z.ZodIssueCode.custom,
                    path: [field],
                    message: `${MSG}.number_invalid`,
                });
            }
        }

        if (
            data.min !== '' &&
            data.max !== '' &&
            Number(data.min) > Number(data.max)
        ) {
            ctx.addIssue({
                code: z.ZodIssueCode.custom,
                path: ['max'],
                message: `${MSG}.range_invalid`,
            });
        }
        if (
            data.min_length !== '' &&
            data.max_length !== '' &&
            Number(data.min_length) > Number(data.max_length)
        ) {
            ctx.addIssue({
                code: z.ZodIssueCode.custom,
                path: ['max_length'],
                message: `${MSG}.range_invalid`,
            });
        }
    });

export type CustomFieldFormValues = z.infer<typeof customFieldFormSchema>;
