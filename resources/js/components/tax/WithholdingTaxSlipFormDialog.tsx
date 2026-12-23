'use client';

import { memo, useEffect } from 'react';
import { useFormContext } from 'react-hook-form';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { DatePickerField } from '@/components/common/DatePickerField';
import { InputField } from '@/components/common/InputField';
import SelectField, { type Option } from '@/components/common/SelectField';
import { TaxEntityFormShell } from '@/components/tax/TaxEntityFormShell';
import {
    taxPeriodMonthOptions,
    taxPeriodYearOptions,
} from '@/components/tax/taxPeriodOptions';
import {
    useFormOpenCycleKey,
    useTaxFormText,
} from '@/components/tax/useTaxFormText';
import { useEntityForm } from '@/hooks/useEntityForm';
import {
    type WithholdingTaxDirection,
    type WithholdingTaxSlip,
    type WithholdingTaxSlipFormData,
} from '@/types/tax';
import { withholdingTaxSlipFormSchema } from '@/utils/schemas';

interface WithholdingTaxSlipFormDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: WithholdingTaxSlip | null;
    onSubmit: (data: WithholdingTaxSlipFormData) => void;
    isLoading?: boolean;
}

type NamedOption = { id: number } & Record<string, string | number>;

const FORM_PREFIX = 'form_fields.withholding_tax_slips';

const DIRECTION_RECEIVABLE_CREDIT: WithholdingTaxDirection =
    'receivable_credit';
const DIRECTION_PAYABLE_WITHHELD: WithholdingTaxDirection = 'payable_withheld';

const PERIOD_MONTH_OPTIONS: Option[] = taxPeriodMonthOptions();
const PERIOD_YEAR_OPTIONS: Option[] = taxPeriodYearOptions(
    new Date().getFullYear(),
);

const emptyForm = (): WithholdingTaxSlipFormData => ({
    direction: DIRECTION_PAYABLE_WITHHELD,
    slip_number: '',
    slip_date: '',
    tax_period_month: '',
    tax_period_year: '',
    tax_rule_id: '',
    branch_id: '',
    customer_invoice_id: '',
    supplier_bill_id: '',
    dpp_amount: '',
    rate_percent_snapshot: '',
    counterparty_name: '',
    counterparty_npwp_16: '',
    counterparty_nik: '',
    counterparty_nitku_22: '',
});

const getWithholdingTaxSlipFormDefaults = (
    entity?: WithholdingTaxSlip | null,
): WithholdingTaxSlipFormData => {
    if (!entity) {
        return emptyForm();
    }

    return {
        ...emptyForm(),
        direction: entity.direction,
        slip_number: entity.slip_number,
        slip_date: entity.slip_date,
        tax_period_month: entity.tax_period_month
            ? String(entity.tax_period_month)
            : '',
        tax_period_year: entity.tax_period_year
            ? String(entity.tax_period_year)
            : '',
        tax_rule_id: String(entity.tax_rule_id),
        branch_id: String(entity.branch_id),
        customer_invoice_id: entity.customer_invoice_id
            ? String(entity.customer_invoice_id)
            : '',
        supplier_bill_id: entity.supplier_bill_id
            ? String(entity.supplier_bill_id)
            : '',
        dpp_amount: entity.dpp_amount,
        rate_percent_snapshot: entity.rate_percent_snapshot ?? '',
        counterparty_name: entity.counterparty_name,
        counterparty_npwp_16: entity.counterparty_npwp_16 ?? '',
        counterparty_nik: entity.counterparty_nik ?? '',
        counterparty_nitku_22: entity.counterparty_nitku_22 ?? '',
    };
};

/**
 * Membaca arah dan mengosongkan FK tautan arah lawan saat arah berganti (backend membersihkannya juga).
 */
function useDirectionWithClearedLink(): WithholdingTaxDirection {
    const { watch, setValue } = useFormContext<WithholdingTaxSlipFormData>();
    const direction = watch('direction');

    useEffect(() => {
        if (direction === DIRECTION_RECEIVABLE_CREDIT) {
            setValue('supplier_bill_id', '', { shouldDirty: true });
        } else if (direction === DIRECTION_PAYABLE_WITHHELD) {
            setValue('customer_invoice_id', '', { shouldDirty: true });
        }
    }, [direction, setValue]);

    return direction;
}

/**
 * Tautan dokumen mengikuti arah: receivable_credit -> faktur penjualan,
 * payable_withheld -> tagihan pemasok (sesuai StoreWithholdingTaxSlipRequest).
 */
function WithholdingTaxSlipLinkFields({
    direction,
}: Readonly<{ direction: WithholdingTaxDirection }>) {
    const { ft } = useTaxFormText(FORM_PREFIX);

    if (direction === DIRECTION_RECEIVABLE_CREDIT) {
        return (
            <AsyncSelectField<NamedOption>
                key={direction}
                name="customer_invoice_id"
                label={ft('customer_invoice', 'Customer invoice')}
                url="/api/customer-invoices"
                placeholder={ft(
                    'customer_invoice_placeholder',
                    'Select a customer invoice',
                )}
                labelFn={(item) => String(item.invoice_number ?? item.id)}
            />
        );
    }

    return (
        <AsyncSelectField<NamedOption>
            key={direction}
            name="supplier_bill_id"
            label={ft('supplier_bill', 'Supplier bill')}
            url="/api/supplier-bills"
            placeholder={ft(
                'supplier_bill_placeholder',
                'Select a supplier bill',
            )}
            labelFn={(item) => String(item.bill_number ?? item.id)}
        />
    );
}

/**
 * Perubahan aturan pajak menghapus kutipan tarif lama agar tarif dihitung ulang dari master.
 */
function TaxRuleField({ initialLabel }: Readonly<{ initialLabel?: string }>) {
    const { ft } = useTaxFormText(FORM_PREFIX);
    const { setValue } = useFormContext<WithholdingTaxSlipFormData>();

    return (
        <AsyncSelectField<NamedOption>
            name="tax_rule_id"
            label={ft('tax_rule', 'Withholding tax rule')}
            url="/api/tax-rules?owned=1&is_active=1&is_withholding=1"
            placeholder={ft('tax_rule_placeholder', 'Select a tax rule')}
            labelFn={(item) => String(item.name ?? item.id)}
            initialLabel={initialLabel}
            onItemSelect={() =>
                setValue('rate_percent_snapshot', '', { shouldDirty: true })
            }
        />
    );
}

function WithholdingTaxSlipFormFields({
    entity,
}: Readonly<{ entity?: WithholdingTaxSlip | null }>) {
    const { ft } = useTaxFormText(FORM_PREFIX);
    const direction = useDirectionWithClearedLink();

    const directionOptions: Option[] = [
        {
            value: DIRECTION_RECEIVABLE_CREDIT,
            label: ft(
                'direction_receivable_credit',
                'Credit (customer withheld)',
            ),
        },
        {
            value: DIRECTION_PAYABLE_WITHHELD,
            label: ft(
                'direction_payable_withheld',
                'Withheld (supplier payment)',
            ),
        },
    ];

    const isEdit = entity !== null && entity !== undefined;

    return (
        <>
            <SelectField
                name="direction"
                label={ft('direction', 'Direction')}
                options={directionOptions}
                disabled={isEdit}
            />
            {!isEdit && (
                <AsyncSelectField<NamedOption>
                    name="branch_id"
                    label={ft('branch', 'Branch')}
                    url="/api/branches"
                    placeholder={ft('branch_placeholder', 'Select a branch')}
                    labelFn={(item) => String(item.name ?? item.id)}
                />
            )}
            <InputField
                name="slip_number"
                label={ft('slip_number', 'Slip number')}
                placeholder={ft(
                    'slip_number_placeholder',
                    'e.g. BPPPH-2026-0001',
                )}
            />
            <DatePickerField
                name="slip_date"
                label={ft('slip_date', 'Slip date')}
            />
            <SelectField
                name="tax_period_month"
                label={ft('tax_period_month', 'Tax period month')}
                options={PERIOD_MONTH_OPTIONS}
            />
            <SelectField
                name="tax_period_year"
                label={ft('tax_period_year', 'Tax period year')}
                options={PERIOD_YEAR_OPTIONS}
            />
            <TaxRuleField
                initialLabel={
                    entity
                        ? (entity.tax_rule?.name ?? String(entity.tax_rule_id))
                        : undefined
                }
            />
            <WithholdingTaxSlipLinkFields direction={direction} />
            <InputField
                name="dpp_amount"
                label={ft('dpp_amount', 'DPP amount')}
                inputMode="decimal"
            />
            <InputField
                name="rate_percent_snapshot"
                label={ft('rate_percent', 'Rate (%)')}
                inputMode="decimal"
            />
            <InputField
                name="counterparty_name"
                label={ft('counterparty_name', 'Counterparty name')}
            />
            <InputField
                name="counterparty_npwp_16"
                label={ft(
                    'counterparty_npwp_16',
                    'Counterparty NPWP (16 digits)',
                )}
                inputMode="numeric"
            />
            <InputField
                name="counterparty_nik"
                label={ft('counterparty_nik', 'Counterparty NIK (16 digits)')}
                inputMode="numeric"
            />
            <InputField
                name="counterparty_nitku_22"
                label={ft(
                    'counterparty_nitku_22',
                    'Counterparty NITKU (22 digits)',
                )}
                inputMode="numeric"
            />
        </>
    );
}

function WithholdingTaxSlipFormInner({
    open,
    onOpenChange,
    entity,
    onSubmit,
    isLoading = false,
}: Readonly<WithholdingTaxSlipFormDialogProps>) {
    const { tf } = useTaxFormText(FORM_PREFIX);
    const form = useEntityForm<WithholdingTaxSlipFormData, WithholdingTaxSlip>({
        schema: withholdingTaxSlipFormSchema,
        getDefaults: getWithholdingTaxSlipFormDefaults,
        entity,
    });

    return (
        <TaxEntityFormShell<WithholdingTaxSlipFormData>
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={
                entity
                    ? tf('edit_title', 'Edit Withholding Tax Slip')
                    : tf('add_title', 'Add Withholding Tax Slip')
            }
            onSubmit={onSubmit}
            isLoading={isLoading}
        >
            <WithholdingTaxSlipFormFields entity={entity} />
        </TaxEntityFormShell>
    );
}

export const WithholdingTaxSlipFormDialog =
    memo<WithholdingTaxSlipFormDialogProps>(
        function WithholdingTaxSlipFormDialog(props) {
            const formKey = useFormOpenCycleKey(
                props.open,
                props.entity?.ulid ?? 'create',
            );

            return <WithholdingTaxSlipFormInner key={formKey} {...props} />;
        },
    );
