'use client';

import { useWatch } from 'react-hook-form';

import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import SelectField from '@/components/common/SelectField';
import { ViewField } from '@/components/common/ViewField';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import { useCreatePurchaseNotaRetur } from '@/hooks/useSupplierReturnNotaRetur';
import { type SupplierReturn } from '@/types/supplier-return';
import {
    type PurchaseNotaReturFormData,
    type PurchaseNotaReturOriginal,
} from '@/types/tax';
import { toDateInputValue } from '@/utils/date-format';
import { formatCurrency } from '@/utils/formatters';
import { purchaseNotaReturFormSchema } from '@/utils/schemas';

interface PurchaseNotaReturDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity: SupplierReturn;
    originals: PurchaseNotaReturOriginal[];
}

export function PurchaseNotaReturDialog({
    open,
    onOpenChange,
    entity,
    originals,
}: Readonly<PurchaseNotaReturDialogProps>) {
    const { t } = useTranslation();
    const create = useCreatePurchaseNotaRetur(entity.ulid, () =>
        onOpenChange(false),
    );
    const form = useEntityForm<PurchaseNotaReturFormData, SupplierReturn>({
        schema: purchaseNotaReturFormSchema,
        getDefaults: (supplierReturn) => {
            const today = toDateInputValue(new Date());
            const returnDate = supplierReturn?.return_date ?? today;
            const onlyOriginal = originals.length === 1 ? originals[0] : null;

            return {
                original_tax_invoice_id: onlyOriginal
                    ? String(onlyOriginal.id)
                    : '',
                tax_invoice_number: '',
                tax_date: returnDate > today ? returnDate : today,
            };
        },
        entity,
    });
    const originalId = useWatch({
        control: form.control,
        name: 'original_tax_invoice_id',
    });
    const original = originals.find(({ id }) => String(id) === originalId);

    return (
        <EntityForm<PurchaseNotaReturFormData>
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={t('purchase_nota_retur.create_title')}
            onSubmit={(data) => create.mutate(data)}
            isLoading={create.isPending}
        >
            <SelectField
                name="original_tax_invoice_id"
                label={t('purchase_nota_retur.original')}
                placeholder={t('purchase_nota_retur.original_placeholder')}
                options={originals.map((option) => ({
                    value: String(option.id),
                    label: [option.tax_invoice_number, option.bill_number]
                        .filter(Boolean)
                        .join(' · '),
                }))}
            />
            <InputField
                name="tax_invoice_number"
                label={t('purchase_nota_retur.number')}
            />
            <DatePickerField
                name="tax_date"
                label={t('purchase_nota_retur.date')}
            />
            {original && (
                <div
                    className="grid grid-cols-2 gap-3 rounded-xl bg-card p-3 tabular-nums"
                    data-testid="nota-retur-preview"
                >
                    <ViewField
                        label={t('tax_invoices.dpp')}
                        value={formatCurrency(original.dpp_idr)}
                    />
                    <ViewField
                        label={t('tax_invoices.ppn')}
                        value={formatCurrency(original.ppn_idr)}
                    />
                    <p className="col-span-2 text-xs text-muted-foreground">
                        {t('purchase_nota_retur.computed_hint')}
                    </p>
                </div>
            )}
        </EntityForm>
    );
}
