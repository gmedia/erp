'use client';

import { zodResolver } from '@hookform/resolvers/zod';
import { useMemo } from 'react';
import { type Resolver, useForm } from 'react-hook-form';

import { InputField } from '@/components/common/InputField';
import {
    ItemAccountSelectField,
    ItemFormDialogShell,
    ItemNotesField,
    ItemProductUnitFields,
} from '@/components/common/ItemFormDialog';
import { ItemPricingFields } from '@/components/common/ItemPricingFields';
import { useTranslation } from '@/contexts/i18n-context';
import { useResetFormOnDefaultValues } from '@/hooks/useResetFormOnDefaultValues';
import { type CustomerInvoiceItemFormData } from '@/types/customer-invoice';
import { getCustomerInvoiceItemDefaults } from '@/utils/customer-invoice-item';
import { customerInvoiceItemSchema } from '@/utils/schemas';

interface CustomerInvoiceItemFormDialogProps {
    readonly open: boolean;
    readonly onOpenChange: (open: boolean) => void;
    readonly item: CustomerInvoiceItemFormData | null;
    readonly onSave: (data: CustomerInvoiceItemFormData) => void;
}

export function CustomerInvoiceItemFormDialog({
    open,
    onOpenChange,
    item,
    onSave,
}: CustomerInvoiceItemFormDialogProps) {
    const { t } = useTranslation();
    const fl = (key: string, fallback: string) => {
        const translated = t(`form_fields.customer_invoices.${key}`);
        return translated === `form_fields.customer_invoices.${key}`
            ? fallback
            : translated;
    };
    const defaultValues = useMemo(
        () => getCustomerInvoiceItemDefaults(item),
        [item],
    );

    const form = useForm<
        CustomerInvoiceItemFormData,
        unknown,
        CustomerInvoiceItemFormData
    >({
        resolver: zodResolver(customerInvoiceItemSchema) as Resolver<
            CustomerInvoiceItemFormData,
            unknown,
            CustomerInvoiceItemFormData
        >,
        defaultValues,
    });

    useResetFormOnDefaultValues(form, defaultValues, { enabled: open });

    return (
        <ItemFormDialogShell
            open={open}
            onOpenChange={onOpenChange}
            item={item}
            form={form}
            onSave={onSave}
            itemDescription="invoice item"
        >
            <ItemProductUnitFields
                form={form}
                open={open}
                productInitialId={defaultValues.product_id}
                productInitialLabel={defaultValues.product_label}
                unitInitialId={defaultValues.unit_id}
                unitInitialLabel={defaultValues.unit_label}
            />
            <div className="grid grid-cols-1 gap-4">
                <ItemAccountSelectField
                    form={form}
                    open={open}
                    name="account_id"
                    labelName="account_label"
                    initialId={defaultValues.account_id}
                    initialLabel={defaultValues.account_label}
                />
                <InputField
                    name="description"
                    label={fl('item_description', 'Description')}
                    placeholder={fl(
                        'item_description_placeholder',
                        'Enter description',
                    )}
                />
            </div>
            <ItemPricingFields />
            <ItemNotesField />
        </ItemFormDialogShell>
    );
}
