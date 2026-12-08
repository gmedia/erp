import * as z from 'zod';
import {
    ACTION_QUANTITY_PATTERN,
    DATE_PATTERN,
    MONEY_PATTERN,
    ORDER_QUANTITY_PATTERN,
} from './production-order-helpers';

const orderBaseSchema = z.object({
    branch_id: z.string(),
    product_id: z.string(),
    bom_version_id: z.string(),
    quantity: z
        .string()
        .refine(
            (value) => ORDER_QUANTITY_PATTERN.test(value) && Number(value) > 0,
            { message: 'validation.production_order.quantity_invalid' },
        ),
    source_warehouse_id: z.string(),
    target_warehouse_id: z.string(),
    sales_order_id: z.string(),
    planned_start_date: z.string().regex(DATE_PATTERN, {
        message: 'validation.production_order.date_invalid',
    }),
    planned_end_date: z.string(),
    notes: z.string().max(2000),
});

export type ProductionOrderFormData = z.infer<typeof orderBaseSchema>;

/**
 * Validasi form perintah produksi yang mengikuti `SaveProductionOrderRequest`: angka wajib desimal polos
 * (tanpa notasi ilmiah), produk jadi wajib saat tambah, dan tanggal selesai tidak boleh sebelum mulai.
 */
export function createProductionOrderFormSchema(
    isEdit: boolean,
    requireBranch = false,
) {
    return orderBaseSchema.superRefine((data, ctx) => {
        if (!isEdit && requireBranch && Number(data.branch_id) < 1) {
            ctx.addIssue({
                code: 'custom',
                path: ['branch_id'],
                message: 'validation.production_order.branch_required',
            });
        }

        if (!isEdit && Number(data.product_id) < 1) {
            ctx.addIssue({
                code: 'custom',
                path: ['product_id'],
                message: 'validation.production_order.product_required',
            });
        }

        if (data.planned_end_date !== '') {
            if (!DATE_PATTERN.test(data.planned_end_date)) {
                ctx.addIssue({
                    code: 'custom',
                    path: ['planned_end_date'],
                    message: 'validation.production_order.date_invalid',
                });
            } else if (data.planned_end_date < data.planned_start_date) {
                ctx.addIssue({
                    code: 'custom',
                    path: ['planned_end_date'],
                    message:
                        'validation.manufacturing.production_order_date_range',
                });
            }
        }
    });
}

const issueLineSchema = z.object({
    id: z.number(),
    quantity_used: z.string(),
    product_lot_id: z.string(),
});

const issueBaseSchema = z.object({
    issue_date: z.string().regex(DATE_PATTERN, {
        message: 'validation.production_order.date_invalid',
    }),
    items: z.array(issueLineSchema),
});

export type ProductionOrderIssueFormData = z.infer<typeof issueBaseSchema>;

export const productionOrderIssueSchema = issueBaseSchema.superRefine(
    (data, ctx) => {
        data.items.forEach((line, index) => {
            if (!ACTION_QUANTITY_PATTERN.test(line.quantity_used)) {
                ctx.addIssue({
                    code: 'custom',
                    path: ['items', index, 'quantity_used'],
                    message: 'validation.production_order.quantity_invalid',
                });
            }
        });
    },
);

const completeBaseSchema = z.object({
    completion_date: z.string().regex(DATE_PATTERN, {
        message: 'validation.production_order.date_invalid',
    }),
    quantity_completed: z.string(),
    quantity_scrapped: z.string(),
    overhead_cost: z.string(),
    lot_number: z.string().max(64),
    expiry_date: z.string(),
    serial_numbers: z.string(),
});

export type ProductionOrderCompleteFormData = z.infer<
    typeof completeBaseSchema
>;

export const productionOrderCompleteSchema = completeBaseSchema.superRefine(
    (data, ctx) => {
        if (
            !ACTION_QUANTITY_PATTERN.test(data.quantity_completed) ||
            Number(data.quantity_completed) <= 0
        ) {
            ctx.addIssue({
                code: 'custom',
                path: ['quantity_completed'],
                message: 'validation.production_order.output_invalid',
            });
        }

        if (
            data.quantity_scrapped !== '' &&
            !ACTION_QUANTITY_PATTERN.test(data.quantity_scrapped)
        ) {
            ctx.addIssue({
                code: 'custom',
                path: ['quantity_scrapped'],
                message: 'validation.production_order.quantity_invalid',
            });
        }

        if (
            data.overhead_cost !== '' &&
            !MONEY_PATTERN.test(data.overhead_cost)
        ) {
            ctx.addIssue({
                code: 'custom',
                path: ['overhead_cost'],
                message: 'validation.production_order.money_invalid',
            });
        }

        if (data.expiry_date !== '' && !DATE_PATTERN.test(data.expiry_date)) {
            ctx.addIssue({
                code: 'custom',
                path: ['expiry_date'],
                message: 'validation.production_order.date_invalid',
            });
        }
    },
);

const reverseBaseSchema = z.object({
    reversal_date: z.string().regex(DATE_PATTERN, {
        message: 'validation.production_order.date_invalid',
    }),
    reason: z
        .string()
        .trim()
        .min(1, { message: 'validation.production_order.reason_required' })
        .max(500),
});

export type ProductionOrderReverseFormData = z.infer<typeof reverseBaseSchema>;

export const productionOrderReverseSchema = reverseBaseSchema;
