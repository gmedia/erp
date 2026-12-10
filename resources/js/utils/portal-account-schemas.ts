import { z } from 'zod';

const MSG = 'validation.portal_accounts';

const baseSchema = z.object({
    portal_type: z.enum(['customer', 'supplier']),
    customer_id: z.string(),
    supplier_id: z.string(),
    name: z
        .string()
        .trim()
        .min(1, { message: `${MSG}.name_required` })
        .max(150),
    email: z
        .string()
        .trim()
        .min(1, { message: `${MSG}.email_invalid` })
        .email({ message: `${MSG}.email_invalid` })
        .max(191),
    password: z.string().max(255),
    is_active: z.boolean(),
});

function partyIssue(
    data: {
        portal_type: 'customer' | 'supplier';
        customer_id: string;
        supplier_id: string;
    },
    context: z.RefinementCtx,
): void {
    const partyId =
        data.portal_type === 'customer' ? data.customer_id : data.supplier_id;

    if (partyId.trim() === '') {
        context.addIssue({
            code: 'custom',
            path: [
                data.portal_type === 'customer' ? 'customer_id' : 'supplier_id',
            ],
            message: `${MSG}.party_required`,
        });
    }
}

export function portalAccountSchema(isEdit: boolean) {
    return baseSchema.superRefine((data, context) => {
        partyIssue(data, context);

        if (!isEdit && data.password.length === 0) {
            context.addIssue({
                code: 'custom',
                path: ['password'],
                message: `${MSG}.password_required`,
            });
        }

        if (data.password !== '' && data.password.length < 8) {
            context.addIssue({
                code: 'custom',
                path: ['password'],
                message: `${MSG}.password_min`,
            });
        }
    });
}

export type PortalAccountFormValues = z.infer<typeof baseSchema>;
