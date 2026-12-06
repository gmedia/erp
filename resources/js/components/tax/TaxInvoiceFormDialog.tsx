'use client';

import { memo, useEffect, useRef } from 'react';
import { useFormContext } from 'react-hook-form';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { DatePickerField } from '@/components/common/DatePickerField';
import { InputField } from '@/components/common/InputField';
import SelectField, { type Option } from '@/components/common/SelectField';
import { TextareaField } from '@/components/common/TextareaField';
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
import { type TaxInvoice, type TaxInvoiceFormData } from '@/types/tax';
import { taxInvoiceFormSchema } from '@/utils/schemas';

interface TaxInvoiceFormDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: TaxInvoice | null;
    onSubmit: (data: TaxInvoiceFormData) => void;
    isLoading?: boolean;
}

const FORM_PREFIX = 'form_fields.tax_invoices';

const SOURCE_CUSTOMER_INVOICE = 'App\\Models\\CustomerInvoice';
const SOURCE_SUPPLIER_BILL = 'App\\Models\\SupplierBill';

const SOURCE_ENDPOINTS: Record<string, string> = {
    [SOURCE_CUSTOMER_INVOICE]: '/api/customer-invoices',
    [SOURCE_SUPPLIER_BILL]: '/api/supplier-bills',
};

const SOURCE_NUMBER_FIELDS: Record<string, string> = {
    [SOURCE_CUSTOMER_INVOICE]: 'invoice_number',
    [SOURCE_SUPPLIER_BILL]: 'bill_number',
};

type SourceItem = { id: number } & Record<string, string | number>;

const PERIOD_MONTH_OPTIONS: Option[] = taxPeriodMonthOptions();
const PERIOD_YEAR_OPTIONS: Option[] = taxPeriodYearOptions(
    new Date().getFullYear(),
);

const emptyForm = (): TaxInvoiceFormData => ({
    source_type: '',
    source_id: '',
    tax_invoice_number: '',
    transaction_code: '',
    tax_date: '',
    tax_period_month: '',
    tax_period_year: '',
    tax_exchange_rate: '',
    dpp_idr: '',
    ppn_idr: '',
    ppnbm_idr: '',
    counterparty_npwp_16: '',
    counterparty_nik: '',
    counterparty_nitku_22: '',
    counterparty_address: '',
});

const getTaxInvoiceFormDefaults = (
    entity?: TaxInvoice | null,
): TaxInvoiceFormData => {
    if (!entity) {
        return emptyForm();
    }

    return {
        ...emptyForm(),
        source_type: entity.source_type,
        source_id: String(entity.source_id),
        tax_invoice_number: entity.tax_invoice_number,
        transaction_code: entity.transaction_code ?? '',
        tax_date: entity.tax_date,
        tax_period_month: entity.tax_period_month
            ? String(entity.tax_period_month)
            : '',
        tax_period_year: entity.tax_period_year
            ? String(entity.tax_period_year)
            : '',
        tax_exchange_rate: entity.tax_exchange_rate ?? '',
        dpp_idr: entity.dpp_idr,
        ppn_idr: entity.ppn_idr,
        ppnbm_idr: entity.ppnbm_idr,
        counterparty_npwp_16: entity.counterparty_npwp_16 ?? '',
        counterparty_nik: entity.counterparty_nik ?? '',
        counterparty_nitku_22: entity.counterparty_nitku_22 ?? '',
        counterparty_address: entity.counterparty_address ?? '',
    };
};

function TaxInvoiceSourceFields() {
    const { ft } = useTaxFormText(FORM_PREFIX);
    const { watch, setValue } = useFormContext<TaxInvoiceFormData>();
    const sourceType = watch('source_type') ?? '';
    const endpoint = SOURCE_ENDPOINTS[sourceType];
    const numberField = SOURCE_NUMBER_FIELDS[sourceType];
    const previousSourceType = useRef(sourceType);

    useEffect(() => {
        if (previousSourceType.current !== sourceType) {
            previousSourceType.current = sourceType;
            setValue('source_id', '', { shouldValidate: false });
        }
    }, [sourceType, setValue]);

    const sourceTypeOptions: Option[] = [
        {
            value: SOURCE_CUSTOMER_INVOICE,
            label: ft('source_customer_invoice', 'Customer invoice (output)'),
        },
        {
            value: SOURCE_SUPPLIER_BILL,
            label: ft('source_supplier_bill', 'Supplier bill (input)'),
        },
    ];

    return (
        <>
            <SelectField
                name="source_type"
                label={ft('source_type', 'Source type')}
                options={sourceTypeOptions}
            />
            {endpoint && numberField && (
                <AsyncSelectField<SourceItem>
                    key={sourceType}
                    name="source_id"
                    label={ft('source', 'Source document')}
                    url={endpoint}
                    placeholder={ft(
                        'source_placeholder',
                        'Select a source document',
                    )}
                    labelFn={(item) => String(item[numberField] ?? item.id)}
                />
            )}
        </>
    );
}

function TaxInvoiceFormFields({
    entity,
}: Readonly<{ entity?: TaxInvoice | null }>) {
    const { ft } = useTaxFormText(FORM_PREFIX);

    return (
        <>
            {entity ? (
                <InputField
                    name="source_id"
                    label={ft('source', 'Source document')}
                    disabled
                />
            ) : (
                <TaxInvoiceSourceFields />
            )}
            <InputField
                name="tax_invoice_number"
                label={ft('tax_invoice_number', 'Tax invoice number')}
                placeholder={ft(
                    'tax_invoice_number_placeholder',
                    'e.g. 010-26.00000001',
                )}
            />
            <InputField
                name="transaction_code"
                label={ft('transaction_code', 'Transaction code')}
                placeholder={ft('transaction_code_placeholder', '01')}
            />
            <DatePickerField
                name="tax_date"
                label={ft('tax_date', 'Tax date')}
            />
            {!entity && (
                <>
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
                </>
            )}
            <InputField
                name="tax_exchange_rate"
                label={ft('tax_exchange_rate', 'Tax exchange rate (KMK)')}
                inputMode="decimal"
            />
            <InputField
                name="dpp_idr"
                label={ft('dpp_idr', 'DPP (IDR)')}
                inputMode="decimal"
            />
            <InputField
                name="ppn_idr"
                label={ft('ppn_idr', 'PPN (IDR)')}
                inputMode="decimal"
            />
            <InputField
                name="ppnbm_idr"
                label={ft('ppnbm_idr', 'PPnBM (IDR)')}
                inputMode="decimal"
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
            <TextareaField
                name="counterparty_address"
                label={ft('counterparty_address', 'Counterparty address')}
                rows={2}
            />
        </>
    );
}

function TaxInvoiceFormInner({
    open,
    onOpenChange,
    entity,
    onSubmit,
    isLoading = false,
}: Readonly<TaxInvoiceFormDialogProps>) {
    const { tf } = useTaxFormText(FORM_PREFIX);
    const form = useEntityForm<TaxInvoiceFormData, TaxInvoice>({
        schema: taxInvoiceFormSchema,
        getDefaults: getTaxInvoiceFormDefaults,
        entity,
    });

    // Edit: omit kosong agar nilai tersimpan tidak tertimpa atau memicu 422.
    const handleSubmit = (data: TaxInvoiceFormData) => {
        if (!entity) {
            onSubmit(data);
            return;
        }
        const payload: Partial<TaxInvoiceFormData> = { ...data };
        if (payload.tax_exchange_rate === '') {
            delete payload.tax_exchange_rate;
        }
        if (payload.ppnbm_idr === '') {
            delete payload.ppnbm_idr;
        }
        onSubmit(payload as TaxInvoiceFormData);
    };

    return (
        <TaxEntityFormShell<TaxInvoiceFormData>
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={
                entity
                    ? tf('edit_title', 'Edit Tax Invoice')
                    : tf('add_title', 'Add Tax Invoice')
            }
            onSubmit={handleSubmit}
            isLoading={isLoading}
        >
            <TaxInvoiceFormFields entity={entity} />
        </TaxEntityFormShell>
    );
}

export const TaxInvoiceFormDialog = memo<TaxInvoiceFormDialogProps>(
    function TaxInvoiceFormDialog(props) {
        const formKey = useFormOpenCycleKey(
            props.open,
            props.entity?.ulid ?? 'create',
        );

        return <TaxInvoiceFormInner key={formKey} {...props} />;
    },
);
