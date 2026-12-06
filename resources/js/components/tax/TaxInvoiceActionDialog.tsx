'use client';

import { memo } from 'react';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { DatePickerField } from '@/components/common/DatePickerField';
import { InputField } from '@/components/common/InputField';
import { TaxEntityFormShell } from '@/components/tax/TaxEntityFormShell';
import {
    useFormOpenCycleKey,
    useTaxFormText,
} from '@/components/tax/useTaxFormText';
import { useEntityForm } from '@/hooks/useEntityForm';
import {
    type NotaReturFormData,
    type ReplaceTaxInvoiceFormData,
    type TaxInvoice,
} from '@/types/tax';
import {
    notaReturFormSchema,
    replaceTaxInvoiceFormSchema,
} from '@/utils/schemas';

const FORM_PREFIX = 'form_fields.tax_invoices';

type TaxInvoiceActionMode = 'replace' | 'nota_retur';

interface CreditNoteItem {
    id: number;
    credit_note_number?: string;
}

interface TaxInvoiceActionDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    mode: TaxInvoiceActionMode;
    invoice: TaxInvoice | null;
    onSubmit: (data: ReplaceTaxInvoiceFormData | NotaReturFormData) => void;
    isLoading?: boolean;
}

const replaceDefaults = (
    invoice?: TaxInvoice | null,
): ReplaceTaxInvoiceFormData => ({
    tax_invoice_number: '',
    tax_date: invoice?.tax_date ?? '',
    dpp_idr: invoice?.dpp_idr ?? '',
    ppn_idr: invoice?.ppn_idr ?? '',
    ppnbm_idr: invoice?.ppnbm_idr ?? '',
});

const notaReturDefaults = (invoice?: TaxInvoice | null): NotaReturFormData => ({
    credit_note_id: '',
    tax_invoice_number: '',
    tax_date: invoice?.tax_date ?? '',
    dpp_idr: '',
    ppn_idr: '',
    ppnbm_idr: '',
});

function TaxInvoiceActionFields({
    mode,
}: Readonly<{ mode: TaxInvoiceActionMode }>) {
    const { ft } = useTaxFormText(FORM_PREFIX);

    return (
        <>
            {mode === 'nota_retur' && (
                <AsyncSelectField<CreditNoteItem>
                    name="credit_note_id"
                    label={ft('credit_note', 'Credit note')}
                    url="/api/credit-notes"
                    placeholder={ft(
                        'credit_note_placeholder',
                        'Select a credit note',
                    )}
                    labelFn={(item) =>
                        item.credit_note_number ?? String(item.id)
                    }
                />
            )}
            <InputField
                name="tax_invoice_number"
                label={ft('tax_invoice_number', 'Tax invoice number')}
            />
            <DatePickerField
                name="tax_date"
                label={ft('tax_date', 'Tax date')}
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
        </>
    );
}

function TaxInvoiceActionForm({
    open,
    onOpenChange,
    mode,
    invoice,
    onSubmit,
    isLoading = false,
}: Readonly<TaxInvoiceActionDialogProps>) {
    const { tf } = useTaxFormText(FORM_PREFIX);
    const isReplace = mode === 'replace';

    const form = useEntityForm<
        ReplaceTaxInvoiceFormData | NotaReturFormData,
        TaxInvoice
    >({
        schema: isReplace ? replaceTaxInvoiceFormSchema : notaReturFormSchema,
        getDefaults: (entity) =>
            isReplace ? replaceDefaults(entity) : notaReturDefaults(entity),
        entity: invoice,
    });

    return (
        <TaxEntityFormShell<ReplaceTaxInvoiceFormData | NotaReturFormData>
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={
                isReplace
                    ? tf('replace_title', 'Create replacement invoice')
                    : tf('nota_retur_title', 'Create credit note (nota retur)')
            }
            onSubmit={onSubmit}
            isLoading={isLoading}
        >
            <TaxInvoiceActionFields mode={mode} />
        </TaxEntityFormShell>
    );
}

export const TaxInvoiceActionDialog = memo<TaxInvoiceActionDialogProps>(
    function TaxInvoiceActionDialog(props) {
        const formKey = useFormOpenCycleKey(
            props.open,
            `${props.mode}-${props.invoice?.ulid ?? 'none'}`,
        );

        return <TaxInvoiceActionForm key={formKey} {...props} />;
    },
);
