import * as z from 'zod';

/** Percentage 0-100, optional, defaults to 0 (shared by line items). */
const percentField = () =>
    z.coerce.number().min(0).max(100).optional().default(0);

const linePricingFields = (messages: {
    quantity: string;
    unitPrice: string;
}) => ({
    quantity: z.coerce.number().gt(0, { message: messages.quantity }),
    unit_price: z.coerce.number().min(0, { message: messages.unitPrice }),
    discount_percent: percentField(),
    tax_percent: percentField(),
    notes: z.string().optional(),
});

const isValidEmailAddress = (value: string): boolean => {
    if (!value || value.includes(' ')) {
        return false;
    }

    const atIndex = value.indexOf('@');
    if (atIndex <= 0 || atIndex !== value.lastIndexOf('@')) {
        return false;
    }

    const localPart = value.slice(0, atIndex);
    const domainPart = value.slice(atIndex + 1);

    if (!localPart || !domainPart) {
        return false;
    }

    const dotIndex = domainPart.lastIndexOf('.');
    if (dotIndex <= 0 || dotIndex === domainPart.length - 1) {
        return false;
    }

    return true;
};

const emailValidator = () =>
    z.string().refine((value) => isValidEmailAddress(value), {
        message: 'validation.common.email_invalid',
    });

// Schema for approval delegations
export const approvalDelegationFormSchema = z
    .object({
        delegator_user_id: z.string().min(1, {
            message: 'validation.approval_delegation.delegator_required',
        }),
        delegate_user_id: z.string().min(1, {
            message: 'validation.approval_delegation.delegate_required',
        }),
        approvable_type: z.string().optional(),
        start_date: z.string().min(1, {
            message: 'validation.approval_delegation.start_date_required',
        }),
        end_date: z.string().min(1, {
            message: 'validation.approval_delegation.end_date_required',
        }),
        reason: z.string().optional(),
        is_active: z
            .union([z.boolean(), z.string()])
            .default(true)
            .transform((val) => val === true || val === 'true' || val === '1'),
    })
    .refine((data) => data.delegator_user_id !== data.delegate_user_id, {
        message: 'validation.approval_delegation.same_user',
        path: ['delegate_user_id'],
    })
    .refine((data) => data.end_date >= data.start_date, {
        message: 'validation.approval_delegation.end_before_start',
        path: ['end_date'],
    });

// Schema for simple entities (departments, positions)
export const simpleEntitySchema = z.object({
    name: z.string().min(2, {
        message: 'validation.simple_entity.name_min_2',
    }),
});

export type SimpleEntityFormData = z.infer<typeof simpleEntitySchema>;

/**
 * Product category form schema with name and description.
 */
export const productCategoryFormSchema = z.object({
    name: z
        .string()
        .min(2, { message: 'validation.product_category.name_min_2' }),
    description: z.string().optional(),
});

export type ProductCategoryFormData = z.infer<typeof productCategoryFormSchema>;

/**
 * Unit form schema with name and symbol.
 */
export const unitFormSchema = z.object({
    name: z.string().min(1, { message: 'validation.unit.name_required' }),
    symbol: z
        .string()
        .max(10, { message: 'validation.unit.symbol_max_10' })
        .optional()
        .nullable(),
});

export type UnitFormData = z.infer<typeof unitFormSchema>;

const optionalIdString = z.string().optional().nullable();
const dateString = z
    .string()
    .min(1, { message: 'validation.product_price.effective_from_required' });

export const productPriceFormSchema = z
    .object({
        product_id: z
            .string()
            .min(1, { message: 'validation.product_price.product_required' }),
        customer_category_id: optionalIdString,
        branch_id: optionalIdString,
        price: z
            .string()
            .min(1, { message: 'validation.product_price.price_required' }),
        min_qty: z
            .string()
            .min(1, { message: 'validation.product_price.min_qty_required' }),
        priority: z.string().regex(/^\d+$/, {
            message: 'validation.product_price.priority_invalid',
        }),
        effective_from: dateString,
        effective_until: z.string().optional().nullable(),
        is_tax_inclusive: z.boolean(),
        is_active: z.boolean(),
    })
    .refine(
        (data) =>
            !data.effective_until ||
            data.effective_until >= data.effective_from,
        {
            message: 'product_price.effective_range_invalid',
            path: ['effective_until'],
        },
    );

export type ProductPriceFormData = z.infer<typeof productPriceFormSchema>;

export const documentSequenceFormSchema = z.object({
    document_type: z
        .string()
        .min(1, {
            message: 'validation.document_sequence.document_type_required',
        })
        .max(64),
    prefix: z
        .string()
        .min(1, { message: 'validation.document_sequence.prefix_required' })
        .max(32),
    format_pattern: z
        .string()
        .min(1, { message: 'validation.document_sequence.format_required' })
        .max(100)
        .refine((value) => value.includes('{SEQ}'), {
            message: 'document_sequences.seq_placeholder_required',
        }),
    reset_policy: z.enum(['yearly', 'monthly', 'never']),
    padding: z.string().regex(/^(?:[1-9]|1[0-2])$/, {
        message: 'validation.document_sequence.padding_range',
    }),
    branch_id: optionalIdString,
    is_active: z.boolean(),
});

export type DocumentSequenceFormData = z.infer<
    typeof documentSequenceFormSchema
>;

const quantityString = z.string().regex(/^\d+(\.\d{1,4})?$/, {
    message: 'validation.reorder_point.qty_invalid',
});

export const reorderPointFormSchema = z
    .object({
        warehouse_id: z
            .string()
            .min(1, { message: 'validation.reorder_point.warehouse_required' }),
        product_id: z
            .string()
            .min(1, { message: 'validation.reorder_point.product_required' }),
        preferred_supplier_id: optionalIdString,
        min_qty: quantityString,
        max_qty: quantityString.or(z.literal('')).optional().nullable(),
        reorder_qty: quantityString.refine((value) => Number(value) > 0, {
            message: 'validation.reorder_point.reorder_qty_positive',
        }),
        lead_time_days: z
            .string()
            .regex(/^\d+$/, {
                message: 'validation.reorder_point.lead_time_invalid',
            })
            .refine((value) => Number(value) <= 365, {
                message: 'validation.reorder_point.lead_time_invalid',
            }),
        is_active: z.boolean(),
        notes: z.string().max(1000).optional().nullable(),
    })
    .refine(
        (data) => !data.max_qty || Number(data.max_qty) >= Number(data.min_qty),
        {
            message: 'validation.reorder_point.max_lt_min',
            path: ['max_qty'],
        },
    );

export type ReorderPointFormData = z.infer<typeof reorderPointFormSchema>;

export const productLotFormSchema = z
    .object({
        product_id: z
            .string()
            .min(1, { message: 'validation.product_lot.product_required' }),
        warehouse_id: z
            .string()
            .min(1, { message: 'validation.product_lot.warehouse_required' }),
        lot_number: z
            .string()
            .min(1, { message: 'validation.product_lot.lot_number_required' })
            .max(64, { message: 'validation.product_lot.lot_number_max' }),
        manufacture_date: z.string().optional().nullable(),
        expiry_date: z.string().optional().nullable(),
        status: z.enum(['active', 'quarantine', 'expired', 'depleted']),
        notes: z.string().max(1000).optional().nullable(),
    })
    .refine(
        (data) =>
            !data.manufacture_date ||
            !data.expiry_date ||
            data.expiry_date >= data.manufacture_date,
        {
            message: 'validation.product_lot.expiry_before_manufacture',
            path: ['expiry_date'],
        },
    );

export type ProductLotFormData = z.infer<typeof productLotFormSchema>;

export const productSerialFormSchema = z.object({
    warranty_end_date: z.string().optional().nullable(),
    notes: z.string().max(1000).optional().nullable(),
});

export type ProductSerialFormData = z.infer<typeof productSerialFormSchema>;

// Schema for employee form data
export const employeeFormSchema = z.object({
    employee_id: z
        .string()
        .min(1, { message: 'validation.employee.employee_id_required' }),
    name: z.string().min(2, { message: 'validation.employee.name_min_2' }),
    email: emailValidator(),
    phone: z
        .string()
        .min(10, { message: 'validation.common.phone_min_10' })
        .regex(/^[\d\s\-+().]+$/, {
            message: 'validation.common.phone_invalid',
        })
        .or(z.literal(''))
        .optional(),
    company_id: z
        .string()
        .min(1, { message: 'validation.employee.company_required' }),
    department_id: z
        .string()
        .min(1, { message: 'validation.employee.department_required' }),
    position_id: z
        .string()
        .min(1, { message: 'validation.employee.position_required' }),
    branch_id: z
        .string()
        .min(1, { message: 'validation.employee.branch_required' }),
    salary: z
        .string()
        .optional()
        .transform((val) => val?.replaceAll(',', '').replaceAll(' ', '') || '')
        .pipe(
            z.union([
                z.literal(''),
                z.string().regex(/^\d+(\.\d{1,2})?$/, {
                    message: 'validation.common.salary_invalid',
                }),
            ]),
        ),
    hire_date: z
        .string()
        .min(1, { message: 'validation.employee.hire_date_required' }),
    employment_status: z.enum(['regular', 'intern'], {
        message: 'validation.employee.employment_status_required',
    }),
    termination_date: z.string().optional().nullable(),
});

export type EmployeeFormData = z.infer<typeof employeeFormSchema>;

export const taxIdentityRules = {
    npwp_16: z
        .string()
        .regex(/^\d{16}$/, { message: 'validation.tax.npwp_16_digits' })
        .or(z.literal('')),
    nitku_22: z
        .string()
        .regex(/^\d{22}$/, { message: 'validation.tax.nitku_22_digits' })
        .or(z.literal('')),
    is_pkp: z.boolean(),
    tax_address: z.string().or(z.literal('')),
};

// Schema for customer form data
const partyTaxIdentityFields = () => ({
    ...taxIdentityRules,
    nik: z
        .string()
        .regex(/^\d{16}$/, { message: 'validation.tax.nik_16_digits' })
        .or(z.literal('')),
    pkp_number: z.string().max(64).or(z.literal('')),
    pkp_registered_at: z.string().or(z.literal('')),
});

export const customerFormSchema = z.object({
    name: z.string().min(2, { message: 'validation.customer.name_min_2' }),
    email: emailValidator(),
    phone: z
        .string()
        .min(10, { message: 'validation.common.phone_min_10' })
        .regex(/^[\d\s\-+().]+$/, {
            message: 'validation.common.phone_invalid',
        })
        .or(z.literal('')),
    address: z
        .string()
        .min(5, { message: 'validation.customer.address_min_5' }),
    branch_id: z
        .string()
        .min(1, { message: 'validation.customer.branch_required' }),
    category_id: z
        .string()
        .min(1, { message: 'validation.customer.category_required' }),
    ...partyTaxIdentityFields(),
    status: z.enum(['active', 'inactive'], {
        message: 'validation.customer.status_required',
    }),
    notes: z.string(),
    // Fits decimal(15,2); blank is stored as 0 (no credit limit).
    credit_limit: z
        .string()
        .trim()
        .regex(/^(\d{1,13}(\.\d{1,2})?)?$/, {
            message: 'validation.customer.credit_limit_invalid',
        }),
    payment_reminders_enabled: z.boolean(),
    custom_fields: z.record(z.string(), z.unknown()).optional(),
});

export type CustomerFormData = z.infer<typeof customerFormSchema>;

// Schema for supplier form data
export const supplierFormSchema = z.object({
    name: z.string().min(2, { message: 'validation.supplier.name_min_2' }),
    email: z.union([emailValidator(), z.literal('')]).optional(),
    phone: z
        .string()
        .min(10, { message: 'validation.common.phone_min_10' })
        .regex(/^[\d\s\-+().]+$/, {
            message: 'validation.common.phone_invalid',
        })
        .or(z.literal('')),
    address: z.string().optional(),
    branch_id: z.string().optional(),
    category_id: z
        .string()
        .min(1, { message: 'validation.supplier.category_required' }),
    status: z.enum(['active', 'inactive'], {
        message: 'validation.supplier.status_required',
    }),
    ...partyTaxIdentityFields(),
});

export type SupplierFormData = z.infer<typeof supplierFormSchema>;

export const branchFormSchema = z.object({
    name: z.string().min(2, { message: 'validation.branch.name_min_2' }),
    ...taxIdentityRules,
    tax_office_code: z.string().max(16).or(z.literal('')),
});

export type BranchFormData = z.infer<typeof branchFormSchema>;

export const taxGroupFormSchema = z.object({
    code: z.string().min(1, { message: 'validation.tax_group.code_required' }),
    name: z.string().min(2, { message: 'validation.tax_group.name_min_2' }),
    tax_category: z.enum(['vat', 'withholding', 'composite'], {
        message: 'validation.tax_group.category_required',
    }),
    description: z.string().optional(),
    is_active: z.boolean(),
});

export type TaxGroupFormSchemaData = z.infer<typeof taxGroupFormSchema>;

export const taxRuleFormSchema = z
    .object({
        tax_group_id: z
            .string()
            .min(1, { message: 'validation.tax_rule.group_required' }),
        code: z
            .string()
            .min(1, { message: 'validation.tax_rule.code_required' }),
        name: z.string().min(2, { message: 'validation.tax_rule.name_min_2' }),
        tax_type: z.enum(
            ['ppn_output', 'ppn_input', 'pph_23', 'pph_4_2', 'pph_22', 'ppnbm'],
            { message: 'validation.tax_rule.type_required' },
        ),
        tax_object_code: z.string().max(32).or(z.literal('')),
        rate_percent: z
            .string()
            .regex(/^\d{1,3}(\.\d{1,4})?$/, {
                message: 'validation.tax_rule.rate_invalid',
            })
            .refine((value) => Number(value) <= 100, {
                message: 'validation.tax_rule.rate_invalid',
            }),
        dpp_basis_type: z.enum(
            ['full_price', 'dpp_nilai_lain', 'custom_formula'],
            { message: 'validation.tax_rule.dpp_basis_required' },
        ),
        dpp_multiplier: z.string().regex(/^\d{1,4}(\.\d{1,8})?$/, {
            message: 'validation.tax_rule.multiplier_invalid',
        }),
        is_inclusive: z.boolean(),
        is_withholding: z.boolean(),
        is_creditable: z.boolean(),
        account_id: z
            .string()
            .min(1, { message: 'validation.tax_rule.account_required' }),
        effective_from: z
            .string()
            .min(1, { message: 'validation.tax_rule.effective_from_required' }),
        effective_to: z.string().or(z.literal('')),
        is_active: z.boolean(),
    })
    .refine(
        (data) =>
            data.effective_to === '' ||
            data.effective_to >= data.effective_from,
        {
            message: 'validation.tax_rule.effective_range_invalid',
            path: ['effective_to'],
        },
    );

export type TaxRuleFormSchemaData = z.infer<typeof taxRuleFormSchema>;

export const approveTaxRuleU6FormSchema = z.object({
    consultant_approved_by_name: z
        .string()
        .min(2, { message: 'validation.tax_rule.u6_name_required' }),
    consultant_license_ref: z
        .string()
        .min(2, { message: 'validation.tax_rule.u6_license_required' }),
    u6_verification_notes: z.string().max(5000).or(z.literal('')),
});

export type ApproveTaxRuleU6SchemaData = z.infer<
    typeof approveTaxRuleU6FormSchema
>;

const taxAmountField = z
    .string()
    .regex(/^\d{1,16}(\.\d{1,2})?$/, {
        message: 'validation.tax.amount_invalid',
    })
    .or(z.literal(''));

const taxExchangeRateField = z
    .string()
    .regex(/^\d{1,12}(\.\d{1,6})?$/, {
        message: 'validation.tax.amount_invalid',
    })
    .or(z.literal(''))
    .refine((v) => v === '' || Number(v) > 0, {
        message: 'validation.tax.amount_invalid',
    });

export const taxInvoiceFormSchema = z
    .object({
        source_type: z
            .string()
            .min(1, { message: 'validation.tax_invoice.source_required' }),
        source_id: z
            .string()
            .min(1, { message: 'validation.tax_invoice.source_required' }),
        tax_invoice_number: z
            .string()
            .min(1, { message: 'validation.tax_invoice.number_required' })
            .max(64),
        transaction_code: z.string().max(16).or(z.literal('')),
        tax_date: z
            .string()
            .min(1, { message: 'validation.tax_invoice.date_required' }),
        tax_period_month: z.string().or(z.literal('')),
        tax_period_year: z.string().or(z.literal('')),
        tax_exchange_rate: taxExchangeRateField,
        dpp_idr: z
            .string()
            .min(1, { message: 'validation.tax_invoice.dpp_required' })
            .regex(/^\d{1,16}(\.\d{1,2})?$/, {
                message: 'validation.tax.amount_invalid',
            }),
        ppn_idr: z
            .string()
            .min(1, { message: 'validation.tax_invoice.ppn_required' })
            .regex(/^\d{1,16}(\.\d{1,2})?$/, {
                message: 'validation.tax.amount_invalid',
            }),
        ppnbm_idr: taxAmountField,
        counterparty_npwp_16: taxIdentityRules.npwp_16,
        counterparty_nik: z
            .string()
            .regex(/^\d{16}$/, { message: 'validation.tax.nik_16_digits' })
            .or(z.literal('')),
        counterparty_nitku_22: taxIdentityRules.nitku_22,
        counterparty_address: z.string().or(z.literal('')),
    })
    .refine(
        (data) =>
            (data.tax_period_month === '') === (data.tax_period_year === ''),
        {
            message: 'validation.withholding_tax.period_pair_required',
            path: ['tax_period_year'],
        },
    );

export type TaxInvoiceFormSchemaData = z.infer<typeof taxInvoiceFormSchema>;

const withholdingAmountField = z
    .string()
    .regex(/^\d{1,16}(\.\d{1,4})?$/, {
        message: 'validation.tax.amount_invalid',
    })
    .or(z.literal(''));

export const withholdingTaxSlipFormSchema = z
    .object({
        direction: z.enum(['receivable_credit', 'payable_withheld'], {
            message: 'validation.withholding_tax.direction_required',
        }),
        slip_number: z
            .string()
            .min(1, { message: 'validation.withholding_tax.number_required' })
            .max(64),
        slip_date: z
            .string()
            .min(1, { message: 'validation.withholding_tax.date_required' }),
        tax_period_month: z.string().or(z.literal('')),
        tax_period_year: z.string().or(z.literal('')),
        tax_rule_id: z
            .string()
            .min(1, { message: 'validation.withholding_tax.rule_required' }),
        branch_id: z.string().or(z.literal('')),
        customer_invoice_id: z.string().or(z.literal('')),
        supplier_bill_id: z.string().or(z.literal('')),
        dpp_amount: z
            .string()
            .min(1, { message: 'validation.withholding_tax.dpp_required' })
            .regex(/^\d{1,16}(\.\d{1,2})?$/, {
                message: 'validation.tax.amount_invalid',
            }),
        rate_percent_snapshot: withholdingAmountField,
        counterparty_name: z
            .string()
            .min(1, {
                message: 'validation.withholding_tax.counterparty_required',
            })
            .max(255),
        counterparty_npwp_16: taxIdentityRules.npwp_16,
        counterparty_nik: z
            .string()
            .regex(/^\d{16}$/, { message: 'validation.tax.nik_16_digits' })
            .or(z.literal('')),
        counterparty_nitku_22: taxIdentityRules.nitku_22,
    })
    .refine(
        (data) =>
            (data.tax_period_month === '') === (data.tax_period_year === ''),
        {
            message: 'validation.withholding_tax.period_pair_required',
            path: ['tax_period_year'],
        },
    );

export type WithholdingTaxSlipFormSchemaData = z.infer<
    typeof withholdingTaxSlipFormSchema
>;

export const coretaxExportBatchFormSchema = z.object({
    branch_id: z
        .string()
        .min(1, { message: 'validation.coretax_export.branch_required' }),
    export_type: z
        .string()
        .min(1, { message: 'validation.coretax_export.type_required' }),
    coretax_export_template_id: z
        .string()
        .min(1, { message: 'validation.coretax_export.template_required' }),
    tax_period_month: z
        .string()
        .min(1, { message: 'validation.coretax_export.period_required' }),
    tax_period_year: z
        .string()
        .min(1, { message: 'validation.coretax_export.period_required' }),
    is_simulation: z.boolean(),
});

export type CoretaxExportBatchFormSchemaData = z.infer<
    typeof coretaxExportBatchFormSchema
>;

export const replaceTaxInvoiceFormSchema = z.object({
    tax_invoice_number: z
        .string()
        .min(1, { message: 'validation.tax_invoice.number_required' })
        .max(64),
    tax_date: z
        .string()
        .min(1, { message: 'validation.tax_invoice.date_required' }),
    dpp_idr: taxAmountField.refine((value) => value !== '', {
        message: 'validation.tax.amount_invalid',
    }),
    ppn_idr: taxAmountField.refine((value) => value !== '', {
        message: 'validation.tax.amount_invalid',
    }),
    ppnbm_idr: taxAmountField,
});

export const purchaseNotaReturFormSchema = z.object({
    original_tax_invoice_id: z
        .string()
        .min(1, { message: 'validation.tax_invoice.source_required' }),
    tax_invoice_number: z
        .string()
        .trim()
        .min(1, { message: 'validation.tax_invoice.number_required' })
        .max(64),
    tax_date: z
        .string()
        .min(1, { message: 'validation.tax_invoice.date_required' }),
});

export const notaReturFormSchema = z.object({
    credit_note_id: z
        .string()
        .min(1, { message: 'validation.tax_invoice.credit_note_required' }),
    tax_invoice_number: z
        .string()
        .min(1, { message: 'validation.tax_invoice.number_required' })
        .max(64),
    tax_date: z
        .string()
        .min(1, { message: 'validation.tax_invoice.date_required' }),
    dpp_idr: taxAmountField.refine(
        (value) => value !== '' && Number(value) > 0,
        {
            message: 'validation.tax.amount_invalid',
        },
    ),
    ppn_idr: taxAmountField.refine((value) => value !== '', {
        message: 'validation.tax.amount_invalid',
    }),
    ppnbm_idr: taxAmountField,
});

export const productFormSchema = z.object({
    code: z.string().min(2, { message: 'validation.product.code_min_2' }),
    name: z.string().min(2, { message: 'validation.product.name_min_2' }),
    description: z.string().optional(),
    type: z.enum(
        [
            'raw_material',
            'work_in_progress',
            'finished_good',
            'purchased_good',
            'service',
        ],
        {
            message: 'validation.product.type_required',
        },
    ),
    product_category_id: z
        .string()
        .min(1, { message: 'validation.product.category_required' }),
    unit_id: z.string().min(1, { message: 'validation.product.unit_required' }),
    unit_conversions: z
        .array(
            z.object({
                unit_id: z.string().min(1, {
                    message: 'products.unit_conversion_unit_required',
                }),
                factor: z
                    .string()
                    .regex(/^\d{1,8}(\.\d{1,4})?$/, {
                        message: 'products.unit_conversion_factor_invalid',
                    })
                    .refine((value) => Number(value) > 0, {
                        message: 'products.unit_conversion_factor_invalid',
                    }),
            }),
        )
        .optional(),
    branch_id: z.string().optional(),
    cost: z.string().min(1, { message: 'validation.product.cost_required' }),
    selling_price: z
        .string()
        .min(1, { message: 'validation.product.selling_price_required' }),
    billing_model: z.enum(['one_time', 'subscription', 'both'], {
        message: 'validation.product.billing_model_required',
    }),
    status: z.enum(['active', 'inactive', 'discontinued'], {
        message: 'validation.product.status_required',
    }),
    notes: z.string().optional(),
});

export type ProductFormData = z.infer<typeof productFormSchema>;

/**
 * Fiscal year form schema.
 */
export const fiscalYearFormSchema = z.object({
    name: z.string().min(2, {
        message: 'validation.fiscal_year.name_min_2',
    }),
    start_date: z.string().min(1, {
        message: 'validation.fiscal_year.start_date_required',
    }),
    end_date: z.string().min(1, {
        message: 'validation.fiscal_year.end_date_required',
    }),
    status: z.enum(['open', 'closed', 'locked'], {
        message: 'validation.fiscal_year.status_required',
    }),
});

export type FiscalYearFormData = z.infer<typeof fiscalYearFormSchema>;
export const coaVersionFormSchema = z.object({
    name: z.string().min(1, 'validation.coa_version.name_required').max(255),
    fiscal_year_id: z
        .union([z.number(), z.string()])
        .transform(Number)
        .pipe(z.number().min(1, 'validation.coa_version.fiscal_year_required')),
    status: z.enum(['draft', 'active', 'archived']),
});

export type CoaVersionFormData = z.infer<typeof coaVersionFormSchema>;

// Schema for Journal Entry
export const journalEntryFormSchema = z.object({
    entry_date: z.string().min(1, {
        message: 'validation.journal_entry.date_required',
    }),
    reference: z.string().optional(),
    description: z.string().min(1, {
        message: 'validation.journal_entry.description_required',
    }),
    lines: z
        .array(
            z.object({
                account_id: z.string().min(1, {
                    message: 'validation.journal_entry.account_required',
                }),
                debit: z.coerce.number().min(0),
                credit: z.coerce.number().min(0),
                memo: z.string().optional(),
                account_name: z.string().optional(),
                account_code: z.string().optional(),
                branch_id: z.string().optional(),
                branch_name: z.string().optional(),
                department_id: z.string().optional(),
                department_name: z.string().optional(),
            }),
        )
        .min(2, { message: 'validation.journal_entry.lines_min_two' })
        .refine(
            (lines) =>
                lines.every((line) => {
                    const hasDebit = line.debit > 0;
                    const hasCredit = line.credit > 0;

                    return hasDebit !== hasCredit;
                }),
            {
                message: 'validation.journal_entry.line_debit_or_credit',
                path: ['root'],
            },
        )
        .refine(
            (lines) => {
                const totalDebit = lines.reduce(
                    (sum, line) => sum + (line.debit || 0),
                    0,
                );
                const totalCredit = lines.reduce(
                    (sum, line) => sum + (line.credit || 0),
                    0,
                );
                return Math.abs(totalDebit - totalCredit) < 0.01;
            },
            {
                message: 'validation.journal_entry.totals_must_balance',
                path: ['root'],
            },
        ),
});

export type JournalEntryFormData = z.infer<typeof journalEntryFormSchema>;

/**
 * Asset category form schema with code, name, and useful life.
 */
export const assetCategoryFormSchema = z.object({
    code: z.string().min(2, {
        message: 'validation.asset_category.code_min_2',
    }),
    name: z.string().min(2, {
        message: 'validation.asset_category.name_min_2',
    }),
    useful_life_months_default: z.coerce.number().min(1, {
        message: 'validation.asset_category.useful_life_min_1',
    }),
});

export type AssetCategoryFormData = z.infer<typeof assetCategoryFormSchema>;

/**
 * Asset model form schema.
 */
export const assetModelFormSchema = z.object({
    model_name: z.string().min(2, {
        message: 'validation.asset_model.model_name_min_2',
    }),
    manufacturer: z.string().optional(),
    asset_category_id: z.string().min(1, {
        message: 'validation.asset_model.category_required',
    }),
    specs: z
        .string()
        .optional()
        .refine(
            (val) => {
                if (!val || val.trim() === '') return true;
                try {
                    JSON.parse(val);
                    return true;
                } catch {
                    return false;
                }
            },
            { message: 'validation.asset_model.specs_json' },
        ),
});

export type AssetModelFormData = z.infer<typeof assetModelFormSchema>;

export const accountMappingFormSchema = z
    .object({
        source_coa_version_id: z.string().min(1, {
            message: 'validation.account_mapping.source_coa_version_required',
        }),
        target_coa_version_id: z.string().min(1, {
            message: 'validation.account_mapping.target_coa_version_required',
        }),
        source_account_id: z.string().min(1, {
            message: 'validation.account_mapping.source_account_required',
        }),
        target_account_id: z.string().min(1, {
            message: 'validation.account_mapping.target_account_required',
        }),
        type: z.enum(['merge', 'split', 'rename'], {
            message: 'validation.account_mapping.type_required',
        }),
        notes: z.string().optional(),
    })
    .refine(
        (data) => data.source_coa_version_id !== data.target_coa_version_id,
        {
            message: 'validation.account_mapping.versions_must_differ',
            path: ['target_coa_version_id'],
        },
    );

export type AccountMappingFormData = z.infer<typeof accountMappingFormSchema>;

/**
 * Asset location form schema.
 */
export const assetLocationFormSchema = z.object({
    code: z.string().min(1, {
        message: 'validation.asset_location.code_required',
    }),
    name: z.string().min(2, {
        message: 'validation.asset_location.name_min_2',
    }),
    branch_id: z.string().min(1, {
        message: 'validation.asset_location.branch_required',
    }),
    parent_id: z.string().optional(),
});

export type AssetLocationFormData = z.infer<typeof assetLocationFormSchema>;

export const warehouseFormSchema = z.object({
    code: z.string().min(1, { message: 'validation.warehouse.code_required' }),
    name: z.string().min(2, { message: 'validation.warehouse.name_min_2' }),
    branch_id: z
        .string()
        .min(1, { message: 'validation.warehouse.branch_required' }),
});

export type WarehouseFormData = z.infer<typeof warehouseFormSchema>;

/**
 * Asset form schema.
 */
export const assetFormSchema = z.object({
    asset_code: z.string().min(2, {
        message: 'validation.asset.asset_code_min_2',
    }),
    name: z.string().min(2, { message: 'validation.asset.name_min_2' }),
    asset_category_id: z.string().min(1, {
        message: 'validation.asset.category_required',
    }),
    asset_model_id: z.string().default(''),
    serial_number: z.string().default(''),
    barcode: z.string().default(''),
    branch_id: z.string().min(1, {
        message: 'validation.asset.branch_required',
    }),
    asset_location_id: z.string().default(''),
    department_id: z.string().default(''),
    employee_id: z.string().default(''),
    supplier_id: z.string().default(''),
    purchase_date: z.string().min(1, {
        message: 'validation.asset.purchase_date_required',
    }),
    purchase_cost: z.string().min(1, {
        message: 'validation.asset.purchase_cost_required',
    }),
    currency: z.string().min(3).max(3),
    warranty_end_date: z.string().optional().nullable(),
    status: z.enum(['draft', 'active', 'maintenance', 'disposed', 'lost'], {
        message: 'validation.asset.status_required',
    }),
    condition: z
        .enum(['good', 'needs_repair', 'damaged'])
        .optional()
        .nullable(),
    notes: z.string().default(''),
    depreciation_method: z
        .enum(['straight_line', 'declining_balance'])
        .default('straight_line'),
    depreciation_start_date: z.string().optional().nullable(),
    useful_life_months: z
        .string()
        .regex(/^\d*$/, {
            message: 'validation.asset.useful_life_whole_number',
        })
        .default(''),
    salvage_value: z
        .string()
        .refine((value) => value === '' || Number(value) >= 0, {
            message: 'validation.asset.salvage_value_min_zero',
        })
        .default(''),
    depreciation_expense_account_id: z.string().default(''),
    accumulated_depr_account_id: z.string().default(''),
});

export type AssetFormData = z.infer<typeof assetFormSchema>;

/**
 * Asset movement form schema.
 */
export const assetMovementFormSchema = z.object({
    asset_id: z.string().min(1, {
        message: 'validation.asset_movement.asset_required',
    }),
    movement_type: z.enum(
        ['transfer', 'assign', 'return', 'dispose', 'adjustment'],
        {
            message: 'validation.asset_movement.movement_type_required',
        },
    ),
    moved_at: z.string().min(1, {
        message: 'validation.asset_movement.moved_at_required',
    }),
    to_branch_id: z.string().optional(),
    to_location_id: z.string().optional(),
    to_department_id: z.string().optional(),
    to_employee_id: z.string().optional(),
    reference: z.string().optional(),
    notes: z.string().optional(),
    sale_amount: z.string().optional(),
    sale_account_id: z.string().optional(),
});

export type AssetMovementFormData = z.infer<typeof assetMovementFormSchema>;

export const assetMaintenanceFormSchema = z.object({
    asset_id: z.string().min(1, {
        message: 'validation.asset_maintenance.asset_required',
    }),
    maintenance_type: z.enum(
        ['preventive', 'corrective', 'calibration', 'other'],
        {
            message: 'validation.asset_maintenance.maintenance_type_required',
        },
    ),
    status: z.enum(['scheduled', 'in_progress', 'completed', 'cancelled'], {
        message: 'validation.asset_maintenance.status_required',
    }),
    scheduled_at: z.string().min(1, {
        message: 'validation.asset_maintenance.scheduled_at_required',
    }),
    performed_at: z.string().optional().nullable(),
    supplier_id: z.string().default(''),
    cost: z.string().default('0'),
    notes: z.string().default(''),
});

export type AssetMaintenanceFormData = z.infer<
    typeof assetMaintenanceFormSchema
>;

export const assetStocktakeFormSchema = z.object({
    branch_id: z.string().min(1, {
        message: 'validation.asset_stocktake.branch_required',
    }),
    reference: z.string().min(1, {
        message: 'validation.asset_stocktake.reference_required',
    }),
    planned_at: z.string().min(1, {
        message: 'validation.asset_stocktake.planned_at_required',
    }),
    performed_at: z.string().optional().nullable(),
    status: z.enum(['draft', 'in_progress', 'completed', 'cancelled'], {
        message: 'validation.asset_stocktake.status_required',
    }),
});

export type AssetStocktakeFormData = z.infer<typeof assetStocktakeFormSchema>;

export const assetDepreciationCalculationFormSchema = z.object({
    fiscal_year_id: z.string().min(1, {
        message:
            'validation.asset_depreciation_calculation.fiscal_year_required',
    }),
    period_start: z.string().min(1, {
        message:
            'validation.asset_depreciation_calculation.period_start_required',
    }),
    period_end: z.string().min(1, {
        message:
            'validation.asset_depreciation_calculation.period_end_required',
    }),
});

export type AssetDepreciationCalculationFormData = z.infer<
    typeof assetDepreciationCalculationFormSchema
>;

export const pipelineFormSchema = z.object({
    name: z.string().min(2, { message: 'validation.pipeline.name_min_2' }),
    code: z.string().min(2, { message: 'validation.pipeline.code_min_2' }),
    entity_type: z.string().min(1, {
        message: 'validation.pipeline.entity_type_required',
    }),
    description: z.string().optional(),
    version: z.string().optional(),
    is_active: z.union([z.boolean(), z.string()]).default(true),
    conditions: z
        .string()
        .optional()
        .refine(
            (val) => {
                if (!val || val.trim() === '') return true;
                try {
                    JSON.parse(val);
                    return true;
                } catch {
                    return false;
                }
            },
            { message: 'validation.pipeline.conditions_json' },
        ),
});

export type PipelineFormData = z.infer<typeof pipelineFormSchema>;

export const pipelineStateFormSchema = z.object({
    code: z
        .string()
        .min(1, { message: 'validation.pipeline_state.code_required' }),
    name: z
        .string()
        .min(1, { message: 'validation.pipeline_state.name_required' }),
    type: z.enum(['initial', 'intermediate', 'final']),
    color: z.string().nullable().optional(),
    icon: z.string().nullable().optional(),
    description: z.string().nullable().optional(),
    sort_order: z.union([z.number(), z.string()]).transform(Number),
});

export type PipelineStateFormData = z.infer<typeof pipelineStateFormSchema>;

export const pipelineTransitionActionFormSchema = z.object({
    id: z.number().optional().nullable(),
    action_type: z.enum([
        'update_field',
        'create_record',
        'send_notification',
        'dispatch_job',
        'trigger_approval',
        'webhook',
        'custom',
    ]),
    execution_order: z.union([z.number(), z.string()]).transform(Number),
    config: z
        .string()
        .optional()
        .refine(
            (val) => {
                if (!val || val.trim() === '') return true;
                try {
                    JSON.parse(val);
                    return true;
                } catch {
                    return false;
                }
            },
            { message: 'validation.pipeline_transition_action.config_json' },
        ),
    is_async: z
        .union([z.boolean(), z.string()])
        .default(false)
        .transform((val) => val === 'true' || val === true),
    on_failure: z
        .enum(['abort', 'continue', 'log_and_continue'])
        .default('abort'),
    is_active: z
        .union([z.boolean(), z.string()])
        .default(true)
        .transform((val) => val === 'true' || val === true),
});

export type PipelineTransitionActionFormData = z.infer<
    typeof pipelineTransitionActionFormSchema
>;

export const pipelineTransitionFormSchema = z.object({
    from_state_id: z.number().or(z.string().transform(Number)),
    to_state_id: z.number().or(z.string().transform(Number)),
    name: z
        .string()
        .min(1, { message: 'validation.pipeline_transition.name_required' }),
    code: z
        .string()
        .min(1, { message: 'validation.pipeline_transition.code_required' }),
    description: z.string().nullable().optional(),
    required_permission: z.string().nullable().optional(),
    guard_conditions: z
        .string()
        .optional()
        .refine(
            (val) => {
                if (!val || val.trim() === '') return true;
                try {
                    JSON.parse(val);
                    return true;
                } catch {
                    return false;
                }
            },
            { message: 'validation.pipeline_transition.guard_conditions_json' },
        ),
    requires_confirmation: z
        .union([z.boolean(), z.string()])
        .default(false)
        .transform((val) => val === 'true' || val === true),
    requires_comment: z
        .union([z.boolean(), z.string()])
        .default(false)
        .transform((val) => val === 'true' || val === true),
    requires_approval: z
        .union([z.boolean(), z.string()])
        .default(false)
        .transform((val) => val === 'true' || val === true),
    sort_order: z.union([z.number(), z.string()]).transform(Number),
    is_active: z
        .union([z.boolean(), z.string()])
        .default(true)
        .transform((val) => val === 'true' || val === true),
    actions: z.array(pipelineTransitionActionFormSchema).optional(),
});

export type PipelineTransitionFormData = z.infer<
    typeof pipelineTransitionFormSchema
>;

export const approvalFlowStepSchema = z.object({
    id: z.number().optional(),
    name: z.string().min(1, 'validation.approval_flow.step_name_required'),
    approver_type: z.literal('user'),
    approver_user_id: z.preprocess(
        (val) => (val === '' || val === null ? null : Number(val)),
        z
            .number()
            .nullable()
            .refine((value) => value !== null, {
                message: 'validation.approval_flow.approver_user_required',
            }),
    ),
    required_action: z.enum(['approve', 'review', 'acknowledge']),
    auto_approve_after_hours: z.preprocess(
        (val) => (val === '' || val === null ? null : Number(val)),
        z.number().nullable().optional(),
    ),
    escalate_after_hours: z.preprocess(
        (val) => (val === '' || val === null ? null : Number(val)),
        z.number().nullable().optional(),
    ),
    escalation_user_id: z.preprocess(
        (val) => (val === '' || val === null ? null : Number(val)),
        z.number().nullable().optional(),
    ),
    can_reject: z
        .union([z.boolean(), z.string()])
        .default(true)
        .transform((val) => val === true || val === 'true'),
});

export const approvalFlowFormSchema = z.object({
    name: z.string().min(1, 'validation.approval_flow.name_required'),
    code: z.string().min(1, 'validation.approval_flow.code_required'),
    approvable_type: z
        .string()
        .min(1, 'validation.approval_flow.approvable_type_required'),
    description: z.string().nullable().optional(),
    is_active: z
        .union([z.boolean(), z.string()])
        .transform((val) => val === true || val === 'true'),
    conditions: z.string().nullable().optional(),
    steps: z
        .array(approvalFlowStepSchema)
        .min(1, 'validation.approval_flow.steps_min_one'),
});

export type ApprovalFlowFormData = z.infer<typeof approvalFlowFormSchema>;

export const stockTransferQuantityReceivedSchema = z.preprocess(
    (val) =>
        val === '' || val === null || val === undefined ? null : Number(val),
    z.number().min(0).nullable(),
);

export const stockTransferItemSchema = z.object({
    product_id: z.string().min(1, {
        message: 'validation.stock_transfer.product_required',
    }),
    product_label: z.string().optional(),
    unit_id: z.string().min(1, {
        message: 'validation.stock_transfer.unit_required',
    }),
    unit_label: z.string().optional(),
    quantity: z.coerce.number().gt(0, {
        message: 'validation.stock_transfer.quantity_gt_zero',
    }),
    quantity_received: stockTransferQuantityReceivedSchema,
    unit_cost: z.coerce.number().min(0).optional().default(0),
    notes: z.string().optional(),
});

export const stockTransferFormSchema = z.object({
    transfer_number: z.string().optional(),
    from_warehouse_id: z.string().min(1, {
        message: 'validation.stock_transfer.from_warehouse_required',
    }),
    to_warehouse_id: z
        .string()
        .min(1, { message: 'validation.stock_transfer.to_warehouse_required' }),
    transfer_date: z.string().min(1, {
        message: 'validation.stock_transfer.transfer_date_required',
    }),
    expected_arrival_date: z.string().optional().nullable(),
    status: z.enum(
        [
            'draft',
            'pending_approval',
            'approved',
            'in_transit',
            'received',
            'cancelled',
        ],
        {
            message: 'validation.stock_transfer.status_required',
        },
    ),
    notes: z.string().optional(),
    requested_by: z.string().optional(),
    items: z
        .array(stockTransferItemSchema)
        .min(1, { message: 'validation.stock_transfer.items_min_one' }),
});

export type StockTransferFormData = z.infer<typeof stockTransferFormSchema>;

export const inventoryStocktakeItemSchema = z.object({
    product_id: z
        .string()
        .min(1, { message: 'validation.inventory_stocktake.product_required' }),
    product_label: z.string().optional(),
    unit_id: z
        .string()
        .min(1, { message: 'validation.inventory_stocktake.unit_required' }),
    unit_label: z.string().optional(),
    system_quantity: z.coerce.number().min(0, {
        message: 'validation.inventory_stocktake.system_quantity_min_zero',
    }),
    counted_quantity: z.coerce
        .number()
        .min(0, {
            message: 'validation.inventory_stocktake.counted_quantity_min_zero',
        })
        .optional()
        .default(0),
    notes: z.string().optional(),
});

export const inventoryStocktakeFormSchema = z.object({
    stocktake_number: z.string().optional(),
    warehouse_id: z.string().min(1, {
        message: 'validation.inventory_stocktake.warehouse_required',
    }),
    stocktake_date: z.string().min(1, {
        message: 'validation.inventory_stocktake.stocktake_date_required',
    }),
    status: z.enum(['draft', 'in_progress', 'completed', 'cancelled'], {
        message: 'validation.inventory_stocktake.status_required',
    }),
    product_category_id: z.string().optional(),
    notes: z.string().optional(),
    items: z
        .array(inventoryStocktakeItemSchema)
        .min(1, { message: 'validation.inventory_stocktake.items_min_one' }),
});

export type InventoryStocktakeFormData = z.infer<
    typeof inventoryStocktakeFormSchema
>;

export const stockAdjustmentItemSchema = z.object({
    product_id: z
        .string()
        .min(1, { message: 'validation.stock_adjustment.product_required' }),
    product_label: z.string().optional(),
    unit_id: z
        .string()
        .min(1, { message: 'validation.stock_adjustment.unit_required' }),
    unit_label: z.string().optional(),
    quantity_before: z.coerce
        .number()
        .min(0, {
            message: 'validation.stock_adjustment.quantity_before_min_zero',
        })
        .optional()
        .default(0),
    quantity_adjusted: z.coerce.number().refine((n) => n !== 0, {
        message: 'validation.stock_adjustment.quantity_adjusted_not_zero',
    }),
    unit_cost: z.coerce
        .number()
        .min(0, { message: 'validation.stock_adjustment.unit_cost_min_zero' })
        .optional()
        .default(0),
    reason: z.string().optional(),
});

export const stockAdjustmentFormSchema = z.object({
    adjustment_number: z.string().optional(),
    warehouse_id: z
        .string()
        .min(1, { message: 'validation.stock_adjustment.warehouse_required' }),
    adjustment_date: z.string().min(1, {
        message: 'validation.stock_adjustment.adjustment_date_required',
    }),
    adjustment_type: z.enum(
        [
            'damage',
            'expired',
            'shrinkage',
            'correction',
            'stocktake_result',
            'initial_stock',
            'other',
        ],
        {
            message: 'validation.stock_adjustment.adjustment_type_required',
        },
    ),
    status: z.enum(['draft', 'pending_approval', 'approved', 'cancelled'], {
        message: 'validation.stock_adjustment.status_required',
    }),
    inventory_stocktake_id: z.string().optional(),
    notes: z.string().optional(),
    items: z
        .array(stockAdjustmentItemSchema)
        .min(1, { message: 'validation.stock_adjustment.items_min_one' }),
});

export type StockAdjustmentFormData = z.infer<typeof stockAdjustmentFormSchema>;

export const purchaseRequestFormSchema = z.object({
    pr_number: z.string().optional(),
    branch_id: z
        .string()
        .min(1, { message: 'validation.purchase_request.branch_required' }),
    department_id: z.string().optional(),
    requested_by: z.string().optional(),
    request_date: z.string().min(1, {
        message: 'validation.purchase_request.request_date_required',
    }),
    required_date: z.string().optional().nullable(),
    priority: z.enum(['low', 'normal', 'high', 'urgent'], {
        message: 'validation.purchase_request.priority_required',
    }),
    status: z.enum(
        [
            'draft',
            'pending_approval',
            'approved',
            'rejected',
            'partially_ordered',
            'fully_ordered',
            'cancelled',
        ],
        {
            message: 'validation.purchase_request.status_required',
        },
    ),
    estimated_amount: z.coerce.number().min(0).optional(),
    notes: z.string().optional(),
    rejection_reason: z.string().optional(),
    items: z
        .array(
            z.object({
                product_id: z.string().min(1, {
                    message: 'validation.purchase_request.product_required',
                }),
                unit_id: z.string().min(1, {
                    message: 'validation.purchase_request.unit_required',
                }),
                quantity: z.coerce.number().gt(0, {
                    message: 'validation.purchase_request.quantity_gt_zero',
                }),
                estimated_unit_price: z.coerce
                    .number()
                    .min(0)
                    .optional()
                    .default(0),
                notes: z.string().optional(),
            }),
        )
        .min(1, { message: 'validation.purchase_request.items_min_one' }),
});

export type PurchaseRequestFormData = z.infer<typeof purchaseRequestFormSchema>;

export const purchaseOrderFormSchema = z.object({
    po_number: z.string().optional(),
    supplier_id: z
        .string()
        .min(1, { message: 'validation.purchase_order.supplier_required' }),
    warehouse_id: z
        .string()
        .min(1, { message: 'validation.purchase_order.warehouse_required' }),
    order_date: z
        .string()
        .min(1, { message: 'validation.purchase_order.order_date_required' }),
    expected_delivery_date: z.string().optional().nullable(),
    payment_terms: z.string().optional(),
    currency: z
        .string()
        .min(3, { message: 'validation.purchase_order.currency_required' })
        .max(3),
    status: z.enum(
        [
            'draft',
            'pending_approval',
            'confirmed',
            'rejected',
            'partially_received',
            'fully_received',
            'cancelled',
            'closed',
        ],
        {
            message: 'validation.purchase_order.status_required',
        },
    ),
    notes: z.string().optional(),
    shipping_address: z.string().optional(),
    items: z
        .array(
            z.object({
                purchase_request_item_id: z.string().optional(),
                product_id: z.string().min(1, {
                    message: 'validation.purchase_order.product_required',
                }),
                unit_id: z.string().min(1, {
                    message: 'validation.purchase_order.unit_required',
                }),
                ...linePricingFields({
                    quantity: 'validation.purchase_order.quantity_gt_zero',
                    unitPrice: 'validation.purchase_order.unit_price_min_zero',
                }),
                tax_rule_id: z.string().optional(),
                tax_rule_label: z.string().optional(),
            }),
        )
        .min(1, { message: 'validation.purchase_order.items_min_one' }),
});

export type PurchaseOrderFormData = z.infer<typeof purchaseOrderFormSchema>;

export const goodsReceiptFormSchema = z.object({
    gr_number: z.string().optional(),
    purchase_order_id: z.string().min(1, {
        message: 'validation.goods_receipt.purchase_order_required',
    }),
    warehouse_id: z
        .string()
        .min(1, { message: 'validation.goods_receipt.warehouse_required' }),
    receipt_date: z
        .string()
        .min(1, { message: 'validation.goods_receipt.receipt_date_required' }),
    supplier_delivery_note: z.string().optional(),
    status: z.enum(['draft', 'confirmed', 'cancelled'], {
        message: 'validation.goods_receipt.status_required',
    }),
    received_by: z.string().optional(),
    notes: z.string().optional(),
    items: z
        .array(
            z.object({
                purchase_order_item_id: z.string().min(1, {
                    message: 'validation.goods_receipt.po_item_required',
                }),
                product_id: z.string().min(1, {
                    message: 'validation.goods_receipt.product_required',
                }),
                unit_id: z.string().min(1, {
                    message: 'validation.goods_receipt.unit_required',
                }),
                quantity_received: z.coerce.number().gt(0, {
                    message:
                        'validation.goods_receipt.quantity_received_gt_zero',
                }),
                quantity_accepted: z.coerce.number().min(0, {
                    message:
                        'validation.goods_receipt.quantity_accepted_min_zero',
                }),
                quantity_rejected: z.coerce
                    .number()
                    .min(0)
                    .optional()
                    .default(0),
                unit_price: z.coerce.number().min(0, {
                    message: 'validation.goods_receipt.unit_price_min_zero',
                }),
                notes: z.string().optional(),
            }),
        )
        .min(1, { message: 'validation.goods_receipt.items_min_one' }),
});

export type GoodsReceiptFormData = z.infer<typeof goodsReceiptFormSchema>;

export const supplierReturnFormSchema = z.object({
    return_number: z.string().optional(),
    purchase_order_id: z.string().min(1, {
        message: 'validation.supplier_return.purchase_order_required',
    }),
    goods_receipt_id: z.string().optional(),
    supplier_id: z
        .string()
        .min(1, { message: 'validation.supplier_return.supplier_required' }),
    warehouse_id: z
        .string()
        .min(1, { message: 'validation.supplier_return.warehouse_required' }),
    return_date: z
        .string()
        .min(1, { message: 'validation.supplier_return.return_date_required' }),
    reason: z.enum(
        ['defective', 'wrong_item', 'excess_quantity', 'damaged', 'other'],
        {
            message: 'validation.supplier_return.reason_required',
        },
    ),
    status: z.enum(['draft', 'confirmed', 'cancelled'], {
        message: 'validation.supplier_return.status_required',
    }),
    notes: z.string().optional(),
    items: z
        .array(
            z.object({
                goods_receipt_item_id: z.string().min(1, {
                    message: 'validation.supplier_return.gr_item_required',
                }),
                product_id: z.string().min(1, {
                    message: 'validation.supplier_return.product_required',
                }),
                unit_id: z.string().optional(),
                quantity_returned: z.coerce.number().gt(0, {
                    message:
                        'validation.supplier_return.quantity_returned_gt_zero',
                }),
                unit_price: z.coerce.number().min(0, {
                    message: 'validation.supplier_return.unit_price_min_zero',
                }),
                notes: z.string().optional(),
            }),
        )
        .min(1, { message: 'validation.supplier_return.items_min_one' }),
});

export type SupplierReturnFormData = z.infer<typeof supplierReturnFormSchema>;

/** Dipakai form dan dialog baris: field yang tidak terdaftar di sini dibuang Zod saat disimpan. */
export const supplierBillItemSchema = z.object({
    product_id: z.string().optional(),
    product_label: z.string().optional(),
    account_id: z.string().min(1, {
        message: 'validation.supplier_bill.account_required',
    }),
    account_label: z.string().optional(),
    description: z.string().min(1, {
        message: 'validation.supplier_bill.description_required',
    }),
    ...linePricingFields({
        quantity: 'validation.transaction_item_pricing.quantity_gt_zero',
        unitPrice: 'validation.transaction_item_pricing.unit_price_min_zero',
    }),
    tax_rule_id: z.string().optional(),
    tax_rule_label: z.string().optional(),
    purchase_order_item_id: z.string().optional(),
    purchase_order_item_label: z.string().optional(),
    goods_receipt_item_id: z.string().optional(),
    project_id: z.string().optional(),
    project_task_id: z.string().optional(),
});

export const supplierBillFormSchema = z.object({
    bill_number: z.string().optional(),
    supplier_id: z
        .string()
        .min(1, { message: 'validation.supplier_bill.supplier_required' }),
    branch_id: z
        .string()
        .min(1, { message: 'validation.supplier_bill.branch_required' }),
    department_id: z.string().optional(),
    fiscal_year_id: z
        .string()
        .min(1, { message: 'validation.supplier_bill.fiscal_year_required' }),
    purchase_order_id: z.string().optional(),
    goods_receipt_id: z.string().optional(),
    supplier_invoice_number: z.string().optional(),
    supplier_invoice_date: z.string().nullable().optional(),
    bill_date: z
        .string()
        .min(1, { message: 'validation.supplier_bill.bill_date_required' }),
    due_date: z
        .string()
        .min(1, { message: 'validation.supplier_bill.due_date_required' }),
    payment_terms: z.string().optional(),
    currency: z
        .string()
        .min(1, { message: 'validation.supplier_bill.currency_required' }),
    exchange_rate: z.string().optional().nullable(),
    status: z
        .string()
        .min(1, { message: 'validation.supplier_bill.status_required' }),
    notes: z.string().optional(),
    items: z
        .array(supplierBillItemSchema)
        .min(1, { message: 'validation.supplier_bill.items_min_one' }),
});

export type SupplierBillFormData = z.infer<typeof supplierBillFormSchema>;

export const apPaymentFormSchema = z.object({
    payment_number: z.string().optional(),
    supplier_id: z
        .string()
        .min(1, { message: 'validation.ap_payment.supplier_required' }),
    branch_id: z
        .string()
        .min(1, { message: 'validation.ap_payment.branch_required' }),
    fiscal_year_id: z
        .string()
        .min(1, { message: 'validation.ap_payment.fiscal_year_required' }),
    payment_date: z
        .string()
        .min(1, { message: 'validation.ap_payment.payment_date_required' }),
    payment_method: z
        .string()
        .min(1, { message: 'validation.ap_payment.payment_method_required' }),
    bank_account_id: z
        .string()
        .min(1, { message: 'validation.ap_payment.bank_account_required' }),
    currency: z
        .string()
        .min(1, { message: 'validation.ap_payment.currency_required' }),
    total_amount: z.coerce.number().gt(0, {
        message: 'validation.ap_payment.total_amount_gt_zero',
    }),
    reference: z.string().optional(),
    status: z
        .string()
        .min(1, { message: 'validation.ap_payment.status_required' }),
    notes: z.string().optional(),
    allocations: z
        .array(
            z.object({
                supplier_bill_id: z.string().min(1, {
                    message: 'validation.ap_payment.bill_required',
                }),
                bill_label: z.string().optional(),
                allocated_amount: z.coerce.number().gt(0, {
                    message: 'validation.ap_payment.amount_gt_zero',
                }),
                discount_taken: z.coerce.number().min(0).optional().default(0),
                notes: z.string().optional(),
            }),
        )
        .min(1, { message: 'validation.ap_payment.allocations_min_one' }),
});

export type ApPaymentFormData = z.infer<typeof apPaymentFormSchema>;

const salesDocumentItemBaseSchema = (prefix: string) =>
    z.object({
        product_id: z.string().optional(),
        product_label: z.string().optional(),
        account_id: z.string().min(1, {
            message: `validation.${prefix}.account_required`,
        }),
        account_label: z.string().optional(),
        description: z.string().min(1, {
            message: `validation.${prefix}.description_required`,
        }),
        quantity: z.coerce.number().gt(0, {
            message: `validation.${prefix}.quantity_gt_zero`,
        }),
        unit_price: z.coerce.number().min(0, {
            message: `validation.${prefix}.unit_price_min_zero`,
        }),
        tax_percent: percentField(),
        notes: z.string().optional(),
    });

export const creditNoteItemSchema = salesDocumentItemBaseSchema('credit_note');

export const customerInvoiceItemSchema = salesDocumentItemBaseSchema(
    'customer_invoice',
).extend({
    unit_id: z.string().optional(),
    unit_label: z.string().optional(),
    discount_percent: percentField(),
    tax_rule_id: z.string().optional(),
    tax_rule_label: z.string().optional(),
    sales_order_item_id: z.string().optional(),
    delivery_order_item_id: z.string().optional(),
});

export const customerInvoiceFormSchema = z.object({
    customer_id: z
        .string()
        .min(1, { message: 'validation.customer_invoice.customer_required' }),
    branch_id: z
        .string()
        .min(1, { message: 'validation.customer_invoice.branch_required' }),
    department_id: z.string().optional(),
    fiscal_year_id: z.string().min(1, {
        message: 'validation.customer_invoice.fiscal_year_required',
    }),
    invoice_date: z.string().min(1, {
        message: 'validation.customer_invoice.invoice_date_required',
    }),
    due_date: z.string().min(1, {
        message: 'validation.customer_invoice.due_date_required',
    }),
    payment_terms: z.string().optional(),
    currency: z
        .string()
        .min(1, { message: 'validation.customer_invoice.currency_required' }),
    exchange_rate: z.string().optional().nullable(),
    status: z.enum(
        [
            'draft',
            'sent',
            'partially_paid',
            'paid',
            'overdue',
            'cancelled',
            'void',
        ],
        { message: 'validation.customer_invoice.status_required' },
    ),
    notes: z.string().optional(),
    items: z
        .array(customerInvoiceItemSchema)
        .min(1, { message: 'validation.customer_invoice.items_min_one' }),
});

export type CustomerInvoiceFormData = z.infer<typeof customerInvoiceFormSchema>;

export const arReceiptFormSchema = z.object({
    customer_id: z
        .string()
        .min(1, { message: 'validation.ar_receipt.customer_required' }),
    branch_id: z
        .string()
        .min(1, { message: 'validation.ar_receipt.branch_required' }),
    fiscal_year_id: z
        .string()
        .min(1, { message: 'validation.ar_receipt.fiscal_year_required' }),
    receipt_date: z
        .string()
        .min(1, { message: 'validation.ar_receipt.receipt_date_required' }),
    payment_method: z.enum(
        ['bank_transfer', 'cash', 'check', 'giro', 'credit_card', 'other'],
        { message: 'validation.ar_receipt.payment_method_required' },
    ),
    bank_account_id: z.string().optional(),
    currency: z
        .string()
        .min(1, { message: 'validation.ar_receipt.currency_required' }),
    total_amount: z.coerce.number().gt(0, {
        message: 'validation.ar_receipt.total_amount_gt_zero',
    }),
    reference: z.string().optional(),
    status: z.enum(['draft', 'confirmed', 'reconciled', 'cancelled', 'void'], {
        message: 'validation.ar_receipt.status_required',
    }),
    notes: z.string().optional(),
    allocations: z
        .array(
            z.object({
                customer_invoice_id: z.string().min(1, {
                    message: 'validation.ar_receipt.invoice_required',
                }),
                invoice_label: z.string().optional(),
                allocated_amount: z.coerce.number().gt(0, {
                    message: 'validation.ar_receipt.allocated_amount_gt_zero',
                }),
                discount_given: z.coerce.number().min(0).optional().default(0),
                notes: z.string().optional(),
            }),
        )
        .min(1, { message: 'validation.ar_receipt.allocations_min_one' }),
});

export type ArReceiptFormData = z.infer<typeof arReceiptFormSchema>;

export const creditNoteFormSchema = z.object({
    customer_id: z
        .string()
        .min(1, { message: 'validation.credit_note.customer_required' }),
    customer_invoice_id: z.string().optional(),
    branch_id: z
        .string()
        .min(1, { message: 'validation.credit_note.branch_required' }),
    department_id: z.string().optional(),
    fiscal_year_id: z
        .string()
        .min(1, { message: 'validation.credit_note.fiscal_year_required' }),
    credit_note_date: z.string().min(1, {
        message: 'validation.credit_note.credit_note_date_required',
    }),
    reason: z.enum(['return', 'discount', 'correction', 'bad_debt', 'other'], {
        message: 'validation.credit_note.reason_required',
    }),
    status: z.enum(['draft', 'confirmed', 'applied', 'cancelled', 'void'], {
        message: 'validation.credit_note.status_required',
    }),
    notes: z.string().optional(),
    items: z
        .array(creditNoteItemSchema)
        .min(1, { message: 'validation.credit_note.items_min_one' }),
});

export type CreditNoteFormData = z.infer<typeof creditNoteFormSchema>;

export const budgetLineFormSchema = z.object({
    id: z.number().optional(),
    account_id: z.coerce
        .number()
        .min(1, { message: 'validation.budget_line.account_required' }),
    account_name: z.string().optional(),
    account_code: z.string().optional(),
    period_start: z
        .string()
        .min(1, { message: 'validation.budget_line.period_start_required' }),
    period_end: z
        .string()
        .min(1, { message: 'validation.budget_line.period_end_required' }),
    allocated_amount: z.coerce
        .number()
        .min(0, { message: 'validation.budget_line.amount_min_zero' }),
    notes: z.string().nullable().optional(),
});

export const budgetFormSchema = z.object({
    name: z.string().min(1, { message: 'validation.budget.name_required' }),
    description: z.string().nullable().optional(),
    fiscal_year_id: z.coerce
        .number()
        .min(1, { message: 'validation.budget.fiscal_year_required' }),
    budget_type: z.enum(['operational', 'capital', 'project', 'revenue']),
    lines: z
        .array(budgetLineFormSchema)
        .min(1, { message: 'validation.budget.lines_min_one' }),
});

export type BudgetLineFormData = z.infer<typeof budgetLineFormSchema>;
export type BudgetFormData = z.infer<typeof budgetFormSchema>;

export const salesQuotationItemSchema = z
    .object({
        item_type: z.enum(['stockable', 'service', 'non_stock'], {
            message: 'validation.sales_quotation.item_type_required',
        }),
        product_id: z.string().optional(),
        product_label: z.string().optional(),
        unit_id: z.string().optional(),
        unit_label: z.string().optional(),
        account_id: z.string().optional(),
        account_label: z.string().optional(),
        warehouse_id: z.string().optional(),
        warehouse_label: z.string().optional(),
        description: z.string().optional(),
        quantity: z.coerce.number().gt(0, {
            message: 'validation.sales_quotation.quantity_gt_zero',
        }),
        unit_price: z.coerce.number().min(0, {
            message: 'validation.sales_quotation.unit_price_min_zero',
        }),
        price_source: z
            .enum(['price_list', 'catalog_default', 'manual_override'])
            .optional(),
        is_tax_inclusive: z.boolean().optional(),
        discount_percent: percentField(),
        tax_group_id: z.string().optional(),
        tax_group_label: z.string().optional(),
        tax_percent: z.coerce.number().optional(),
    })
    .superRefine((item, ctx) => {
        // Baris tanpa produk (jasa/non-stok deskriptif) wajib berdeskripsi.
        if (!item.product_id && !item.description?.trim()) {
            ctx.addIssue({
                code: z.ZodIssueCode.custom,
                path: ['description'],
                message: 'validation.sales_quotation.description_required',
            });
        }
    });

export const salesQuotationFormSchema = z
    .object({
        customer_id: z.string().min(1, {
            message: 'validation.sales_quotation.customer_required',
        }),
        branch_id: z.string().min(1, {
            message: 'validation.sales_quotation.branch_required',
        }),
        department_id: z.string().optional(),
        quotation_date: z.string().min(1, {
            message: 'validation.sales_quotation.quotation_date_required',
        }),
        valid_until: z.string().optional(),
        payment_terms: z.string().optional(),
        notes: z.string().optional(),
        items: z
            .array(salesQuotationItemSchema)
            .min(1, { message: 'validation.sales_quotation.items_min_one' }),
    })
    .superRefine((form, ctx) => {
        // Batas berlaku tidak boleh sebelum tanggal penawaran (hanya bila keduanya terisi).
        if (
            form.valid_until &&
            form.quotation_date &&
            form.valid_until < form.quotation_date
        ) {
            ctx.addIssue({
                code: z.ZodIssueCode.custom,
                path: ['valid_until'],
                message: 'validation.sales_quotation.valid_until_before_date',
            });
        }
    });

export type SalesQuotationFormSchemaData = z.infer<
    typeof salesQuotationFormSchema
>;

export const salesOrderMilestoneSchema = z.object({
    name: z.string().min(1, {
        message: 'validation.sales_order.milestone_name_required',
    }),
    percentage: z.coerce
        .number()
        .gt(0, {
            message: 'validation.sales_order.milestone_percentage_gt_zero',
        })
        .max(100, {
            message: 'validation.sales_order.milestone_percentage_gt_zero',
        }),
    amount: z.coerce.number().min(0, {
        message: 'validation.sales_order.milestone_amount_min_zero',
    }),
    due_condition: z.string().optional(),
});

export const salesOrderFormSchema = z
    .object({
        customer_id: z.string().min(1, {
            message: 'validation.sales_order.customer_required',
        }),
        branch_id: z.string().min(1, {
            message: 'validation.sales_order.branch_required',
        }),
        department_id: z.string().optional(),
        order_date: z.string().min(1, {
            message: 'validation.sales_order.order_date_required',
        }),
        expected_delivery_date: z.string().optional(),
        default_warehouse_id: z.string().optional(),
        billing_mode: z.enum(['standard', 'milestone']),
        payment_terms: z.string().optional(),
        notes: z.string().optional(),
        items: z
            .array(salesQuotationItemSchema)
            .min(1, { message: 'validation.sales_order.items_min_one' }),
        milestones: z.array(z.any()).optional(),
    })
    .superRefine((form, ctx) => {
        if (form.billing_mode !== 'milestone') {
            return;
        }

        const milestoneRows = form.milestones ?? [];

        milestoneRows.forEach((row, index) => {
            const parsed = salesOrderMilestoneSchema.safeParse(row);

            if (!parsed.success) {
                parsed.error.issues.forEach((issue) => {
                    ctx.addIssue({
                        ...issue,
                        path: ['milestones', index, ...issue.path],
                    });
                });
            }
        });

        if (milestoneRows.length === 0) {
            ctx.addIssue({
                code: z.ZodIssueCode.custom,
                path: ['milestones'],
                message: 'validation.sales_order.milestones_required',
            });

            return;
        }

        const percentSum = milestoneRows.reduce(
            (sum, row) => sum + Number(row.percentage),
            0,
        );

        if (Math.abs(percentSum - 100) > 0.001) {
            ctx.addIssue({
                code: z.ZodIssueCode.custom,
                path: ['milestones'],
                message: 'validation.sales_order.milestones_must_total_full',
            });
        }
    });

export type SalesOrderFormSchemaData = z.infer<typeof salesOrderFormSchema>;

export const deliveryOrderFormSchema = z.object({
    sales_order_id: z.string().min(1, {
        message: 'validation.delivery_order.sales_order_required',
    }),
    sales_order_label: z.string().optional(),
    warehouse_id: z.string().min(1, {
        message: 'validation.delivery_order.warehouse_required',
    }),
    warehouse_label: z.string().optional(),
    delivery_date: z.string().min(1, {
        message: 'validation.delivery_order.delivery_date_required',
    }),
    shipping_address: z.string().optional(),
    driver_name: z.string().max(120).optional(),
    vehicle_number: z.string().max(32).optional(),
    tracking_number: z.string().max(64).optional(),
    notes: z.string().optional(),
    items: z
        .array(
            z.object({
                sales_order_item_id: z.string().min(1),
                product_label: z.string().optional(),
                remaining_quantity: z.string(),
                quantity_delivered: z
                    .number({
                        message: 'validation.delivery_order.quantity_invalid',
                    })
                    .gt(0, {
                        message: 'validation.delivery_order.quantity_invalid',
                    }),
                notes: z.string().optional(),
            }),
        )
        .min(1, { message: 'validation.delivery_order.items_min_one' }),
});

export type DeliveryOrderFormSchemaData = z.infer<
    typeof deliveryOrderFormSchema
>;

export const salesReturnFormSchema = z.object({
    delivery_order_id: z.string().min(1, {
        message: 'validation.sales_return.delivery_order_required',
    }),
    delivery_order_label: z.string().optional(),
    return_date: z.string().min(1, {
        message: 'validation.sales_return.return_date_required',
    }),
    reason: z
        .string()
        .trim()
        .min(1, { message: 'validation.sales_return.reason_required' })
        .max(255),
    notes: z.string().max(2000).optional(),
    items: z
        .array(
            z.object({
                delivery_order_item_id: z.string().min(1),
                product_label: z.string().optional(),
                returnable_quantity: z.string(),
                quantity: z
                    .number({
                        message: 'validation.sales_return.quantity_invalid',
                    })
                    .gt(0, {
                        message: 'validation.sales_return.quantity_invalid',
                    }),
                unit_price: z
                    .number({
                        message: 'validation.sales_return.unit_price_invalid',
                    })
                    .min(0, {
                        message: 'validation.sales_return.unit_price_invalid',
                    }),
                notes: z.string().max(500).optional(),
            }),
        )
        .min(1, { message: 'validation.sales_return.items_min_one' }),
});

export type SalesReturnFormSchemaData = z.infer<typeof salesReturnFormSchema>;

// Kurs bertanggal efektif (T2A-PR6, #1033). `rate` string desimal maks 6 digit.
export const exchangeRateFormSchema = z
    .object({
        from_currency: z.string().trim().length(3, {
            message: 'validation.exchange_rate.currency_required',
        }),
        to_currency: z.string().trim().length(3, {
            message: 'validation.exchange_rate.currency_required',
        }),
        rate_type: z.enum(['commercial_psak10', 'tax_kmk']),
        rate: z
            .string()
            .min(1, { message: 'validation.exchange_rate.rate_required' })
            .regex(/^\d{1,12}(\.\d{1,6})?$/, {
                message: 'validation.exchange_rate.rate_format',
            }),
        effective_from: z.string().min(1, {
            message: 'validation.exchange_rate.effective_from_required',
        }),
        effective_to: z.string().optional().nullable(),
        branch_id: z.string().optional().nullable(),
        source: z.string().max(100).optional().nullable(),
        notes: z.string().max(1000).optional().nullable(),
    })
    .refine(
        (data) =>
            !data.effective_to ||
            !data.effective_from ||
            data.effective_to >= data.effective_from,
        {
            message: 'validation.exchange_rate.effective_to_before_from',
            path: ['effective_to'],
        },
    );

export type ExchangeRateFormData = z.infer<typeof exchangeRateFormSchema>;

// Penyesuaian manual proyeksi arus kas (T3B-PR5, #1060). `amount` string desimal maks 13 digit + 2 desimal (cocok dengan backend).
export const cashFlowForecastAdjustmentFormSchema = z.object({
    scenario: z.enum(['base', 'optimistic', 'pessimistic']),
    direction: z.enum(['inflow', 'outflow']),
    category: z.enum([
        'capex',
        'tax_installment',
        'loan_repayment',
        'dividend',
        'financing',
        'other',
    ]),
    expected_date: z.string().min(1, {
        message: 'validation.cash_flow_forecast.date_required',
    }),
    amount: z
        .string()
        .trim()
        .regex(/^\d{1,13}(\.\d{1,2})?$/, {
            message: 'validation.cash_flow_forecast.amount_format',
        })
        .refine((value) => Number(value) > 0, {
            message: 'validation.cash_flow_forecast.amount_format',
        }),
    description: z
        .string()
        .trim()
        .min(1, {
            message: 'validation.cash_flow_forecast.description_required',
        })
        .max(255),
    branch_id: z.string().optional().nullable(),
    is_active: z.boolean(),
});

export type CashFlowForecastAdjustmentFormData = z.infer<
    typeof cashFlowForecastAdjustmentFormSchema
>;

// Revaluasi kurs periode-akhir (T2A-PR6, #1033). `reverse_date` wajib > `revaluation_date` bila dijadwalkan.
export const fxRevaluationFormSchema = z
    .object({
        revaluation_date: z
            .string()
            .min(1, { message: 'validation.fx_revaluation.date_required' }),
        branch_id: z.string().optional().nullable(),
        auto_reverse: z.boolean(),
        reverse_date: z.string().optional().nullable(),
        notes: z.string().max(5000).optional().nullable(),
    })
    .refine(
        (data) =>
            !data.auto_reverse ||
            (!!data.reverse_date && data.reverse_date > data.revaluation_date),
        {
            message: 'validation.fx_revaluation.reverse_date_after_revaluation',
            path: ['reverse_date'],
        },
    );

export type FxRevaluationFormData = z.infer<typeof fxRevaluationFormSchema>;

const hrLeaveDaysField = z
    .string()
    .regex(/^\d{1,3}(\.\d{1,2})?$/, {
        message: 'validation.hr_leaves.days_invalid',
    })
    .refine((value) => Number(value) <= 366, {
        message: 'validation.hr_leaves.days_invalid',
    });

export const leaveRequestFormSchema = z
    .object({
        employee_id: z
            .string()
            .min(1, { message: 'validation.hr_leaves.employee_required' }),
        leave_type_id: z
            .string()
            .min(1, { message: 'validation.hr_leaves.leave_type_required' }),
        start_date: z
            .string()
            .min(1, { message: 'validation.hr_leaves.start_date_required' }),
        end_date: z
            .string()
            .min(1, { message: 'validation.hr_leaves.end_date_required' }),
        is_half_day: z.boolean(),
        reason: z
            .string()
            .min(1, { message: 'validation.hr_leaves.reason_required' })
            .max(2000),
        attachment_upload_id: z.string(),
    })
    .refine((data) => data.end_date >= data.start_date, {
        message: 'validation.hr_leaves.date_range_invalid',
        path: ['end_date'],
    });

export const leaveTypeFormSchema = z.object({
    code: z
        .string()
        .min(1, { message: 'validation.hr_leaves.code_required' })
        .max(32)
        .regex(/^[A-Z][A-Z0-9_]*$/, {
            message: 'validation.hr_leaves.code_invalid',
        }),
    name: z
        .string()
        .min(1, { message: 'validation.hr_leaves.name_required' })
        .max(120),
    default_days_per_year: hrLeaveDaysField,
    is_paid: z.boolean(),
    requires_attachment: z.boolean(),
    carry_over_max_days: hrLeaveDaysField,
    is_active: z.boolean(),
});

export const employeeLeaveBalanceFormSchema = z.object({
    employee_id: z
        .string()
        .min(1, { message: 'validation.hr_leaves.employee_required' }),
    leave_type_id: z
        .string()
        .min(1, { message: 'validation.hr_leaves.leave_type_required' }),
    year: z
        .string()
        .regex(/^\d{4}$/, { message: 'validation.hr_leaves.year_invalid' })
        .refine((value) => Number(value) >= 2000 && Number(value) <= 2100, {
            message: 'validation.hr_leaves.year_invalid',
        }),
    entitled_days: hrLeaveDaysField,
    carried_over_days: hrLeaveDaysField,
    used_days: hrLeaveDaysField,
    pending_days: hrLeaveDaysField,
});
