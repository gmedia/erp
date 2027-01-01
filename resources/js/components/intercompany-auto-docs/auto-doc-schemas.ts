import * as z from 'zod';

export const autoDocRuleFormSchema = z
    .object({
        buyer_company_id: z
            .string()
            .min(1, { message: 'intercompany_auto_docs.form.required' }),
        seller_company_id: z
            .string()
            .min(1, { message: 'intercompany_auto_docs.form.required' }),
        buyer_supplier_id: z
            .string()
            .min(1, { message: 'intercompany_auto_docs.form.required' }),
        seller_customer_id: z
            .string()
            .min(1, { message: 'intercompany_auto_docs.form.required' }),
        buyer_branch_id: z.string().optional(),
        seller_branch_id: z.string().optional(),
        buyer_warehouse_id: z.string().optional(),
        seller_warehouse_id: z.string().optional(),
        is_enabled: z.boolean(),
        auto_generate_so_from_po: z.boolean(),
        auto_generate_bill_from_invoice: z.boolean(),
        notes: z.string().max(2000).optional(),
    })
    .superRefine((data, ctx) => {
        if (
            data.buyer_company_id &&
            data.buyer_company_id === data.seller_company_id
        ) {
            ctx.addIssue({
                code: 'custom',
                path: ['seller_company_id'],
                message: 'intercompany_auto_docs.form.same_company',
            });
        }
    });

export type AutoDocRuleFormData = z.infer<typeof autoDocRuleFormSchema>;
