import * as z from 'zod';
import {
    OVERHEAD_PATTERN,
    QUANTITY_PATTERN,
    SEQUENCE_PATTERN,
    WASTE_PATTERN,
} from './bom-helpers';

const DATE_PATTERN = /^\d{4}-\d{2}-\d{2}$/;

const bomLineSchema = z.object({
    raw_material_id: z.string().min(1, {
        message: 'validation.bom.material_required',
    }),
    unit_id: z.string(),
    quantity: z
        .string()
        .refine((value) => QUANTITY_PATTERN.test(value) && Number(value) > 0, {
            message: 'validation.bom.quantity_invalid',
        }),
    waste_percentage: z
        .string()
        .refine(
            (value) =>
                WASTE_PATTERN.test(value) &&
                Number(value) >= 0 &&
                Number(value) <= 100,
            { message: 'validation.bom.waste_invalid' },
        ),
    sequence: z
        .string()
        .refine(
            (value) => SEQUENCE_PATTERN.test(value) && Number(value) <= 65535,
            { message: 'validation.bom.sequence_invalid' },
        ),
    notes: z.string().max(255),
});

const bomBaseSchema = z.object({
    finished_product_id: z.string(),
    code: z
        .string()
        .trim()
        .min(1, { message: 'validation.bom.code_required' })
        .max(40)
        .regex(/^[A-Za-z0-9][A-Za-z0-9._/-]*$/, {
            message: 'validation.bom.code_invalid',
        }),
    name: z
        .string()
        .trim()
        .min(1, { message: 'validation.bom.name_required' })
        .max(255),
    description: z.string().max(2000),
    branch_id: z.string(),
    standard_batch_size: z
        .string()
        .refine((value) => QUANTITY_PATTERN.test(value) && Number(value) > 0, {
            message: 'validation.bom.batch_size_invalid',
        }),
    standard_overhead_cost: z.string().regex(OVERHEAD_PATTERN, {
        message: 'validation.bom.overhead_invalid',
    }),
    effective_from: z.string(),
    effective_to: z.string(),
    notes: z.string().max(2000),
    attachment_upload_id: z.string(),
    lines: z.array(bomLineSchema),
});

export type BomFormData = z.infer<typeof bomBaseSchema>;
export type BomFormLine = z.infer<typeof bomLineSchema>;

interface BomSchemaOptions {
    /** Tambah: produk jadi wajib. Ubah: produk tidak dapat diganti. */
    isEdit: boolean;
    /** Komponen wajib hanya bila ada versi draft yang diedit. */
    requireLines: boolean;
}

/**
 * Validasi form BOM yang mengikuti `SaveBomRequest`: angka wajib desimal polos
 * (tanpa notasi ilmiah), komponen minimal satu dan tidak boleh ganda.
 */
export function createBomFormSchema({
    isEdit,
    requireLines,
}: BomSchemaOptions) {
    return bomBaseSchema.superRefine((data, ctx) => {
        if (!isEdit && Number(data.finished_product_id) < 1) {
            ctx.addIssue({
                code: 'custom',
                path: ['finished_product_id'],
                message: 'validation.bom.product_required',
            });
        }

        for (const field of ['effective_from', 'effective_to'] as const) {
            if (data[field] !== '' && !DATE_PATTERN.test(data[field])) {
                ctx.addIssue({
                    code: 'custom',
                    path: [field],
                    message: 'validation.common.date_invalid',
                });
            }
        }

        if (
            data.effective_from !== '' &&
            data.effective_to !== '' &&
            data.effective_to < data.effective_from
        ) {
            ctx.addIssue({
                code: 'custom',
                path: ['effective_to'],
                message: 'validation.manufacturing.bom_effective_range',
            });
        }

        // Edit header-only (tanpa versi draft): komponen & field versi tidak ikut divalidasi.
        if (!requireLines) {
            return;
        }

        if (data.lines.length === 0) {
            ctx.addIssue({
                code: 'custom',
                path: ['lines'],
                message: 'validation.bom.lines_min_one',
            });
        }

        const seen = new Set<string>();
        data.lines.forEach((line, index) => {
            if (line.raw_material_id === '') {
                return;
            }
            if (seen.has(line.raw_material_id)) {
                ctx.addIssue({
                    code: 'custom',
                    path: ['lines', index, 'raw_material_id'],
                    message: 'validation.bom.material_duplicate',
                });
            }
            seen.add(line.raw_material_id);
        });
    });
}

export const BOM_ATTACHMENT_PURPOSE = 'bom_attachment';
export const BOM_ATTACHMENT_ACCEPT =
    '.pdf,.png,.jpg,.jpeg,.webp,.dxf,.csv,.xlsx';
