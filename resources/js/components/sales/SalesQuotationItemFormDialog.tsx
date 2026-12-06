'use client';

import { zodResolver } from '@hookform/resolvers/zod';
import { useEffect, useMemo } from 'react';
import { type Resolver, useForm, useWatch } from 'react-hook-form';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { InputField } from '@/components/common/InputField';
import {
    ItemFormDialogShell,
    ItemNotesField,
    ItemProductUnitFields,
} from '@/components/common/ItemFormDialog';
import { ItemPricingFields } from '@/components/common/ItemPricingFields';
import SelectField from '@/components/common/SelectField';
import { useTranslation } from '@/contexts/i18n-context';
import { useResetFormOnDefaultValues } from '@/hooks/useResetFormOnDefaultValues';
import { useResolveSalesQuotationPrice } from '@/hooks/useResolveSalesQuotationPrice';
import { type SalesQuotationItemFormData } from '@/types/sales-quotation';
import { salesQuotationItemSchema } from '@/utils/schemas';

interface SalesQuotationItemFormDialogProps {
    readonly open: boolean;
    readonly onOpenChange: (open: boolean) => void;
    readonly item: SalesQuotationItemFormData | null;
    readonly onSave: (data: SalesQuotationItemFormData) => void;
    /** Cabang & tanggal penawaran dipakai untuk meminta harga otomatis. */
    readonly branchId: string;
    readonly transactionDate: string;
}

const ITEM_TYPE_OPTIONS = [
    { value: 'stockable', label: 'Stockable Goods' },
    { value: 'service', label: 'Service' },
    { value: 'non_stock', label: 'Non-Stock Item' },
];

export function SalesQuotationItemFormDialog({
    open,
    onOpenChange,
    item,
    onSave,
    branchId,
    transactionDate,
}: SalesQuotationItemFormDialogProps) {
    const { t } = useTranslation();
    const fl = (key: string, fallback: string) => {
        const translated = t(`form_fields.sales_quotations.${key}`);
        return translated === `form_fields.sales_quotations.${key}`
            ? fallback
            : translated;
    };
    const resolvePrice = useResolveSalesQuotationPrice();

    const defaultValues = useMemo<SalesQuotationItemFormData>(() => {
        if (!item) {
            return {
                item_type: 'stockable',
                product_id: '',
                product_label: '',
                unit_id: '',
                unit_label: '',
                description: '',
                quantity: 1,
                unit_price: 0,
                price_source: 'manual_override',
                discount_percent: 0,
                tax_group_id: '',
                tax_group_label: '',
                notes: '',
            };
        }

        return {
            ...item,
            notes: item.notes ?? '',
        };
    }, [item]);

    const form = useForm<SalesQuotationItemFormData>({
        resolver: zodResolver(salesQuotationItemSchema) as Resolver<
            SalesQuotationItemFormData,
            unknown,
            SalesQuotationItemFormData
        >,
        defaultValues,
    });

    useResetFormOnDefaultValues(form, defaultValues, { enabled: open });

    const productId = useWatch({ control: form.control, name: 'product_id' });
    const quantity = useWatch({ control: form.control, name: 'quantity' });
    const itemType = useWatch({ control: form.control, name: 'item_type' });

    // Harga otomatis saat produk/qty berubah. Harga yang diketik manual (manual_override) tidak ditimpa.
    useEffect(() => {
        if (!productId || itemType === 'service' || itemType === 'non_stock') {
            return;
        }
        const currentSource = form.getValues('price_source');
        if (currentSource === 'manual_override') {
            return;
        }

        let cancelled = false;
        void resolvePrice({
            productId: String(productId),
            branchId,
            transactionDate,
            quantity: Number(quantity) || 0,
        }).then((resolved) => {
            if (cancelled || !resolved) {
                return;
            }
            form.setValue('unit_price', Number(resolved.unit_price), {
                shouldDirty: true,
            });
            form.setValue('price_source', resolved.price_source, {
                shouldDirty: true,
            });
        });

        return () => {
            cancelled = true;
        };
    }, [
        productId,
        quantity,
        itemType,
        branchId,
        transactionDate,
        form,
        resolvePrice,
    ]);

    return (
        <ItemFormDialogShell
            open={open}
            onOpenChange={onOpenChange}
            item={item}
            form={form}
            onSave={onSave}
            itemDescription="quotation item"
        >
            <SelectField
                name="item_type"
                label={fl('item_type', 'Item Type')}
                options={ITEM_TYPE_OPTIONS}
                placeholder={fl('item_type_placeholder', 'Select item type')}
            />
            <ItemProductUnitFields
                form={form}
                open={open}
                productInitialId={defaultValues.product_id}
                productInitialLabel={defaultValues.product_label}
                unitInitialId={defaultValues.unit_id}
                unitInitialLabel={defaultValues.unit_label}
            />
            <InputField
                name="description"
                label={fl('item_description', 'Description')}
                placeholder={fl(
                    'item_description_placeholder',
                    'Enter description (required for service without product)',
                )}
            />
            <ItemPricingFields />
            <AsyncSelectField
                name="tax_group_id"
                label={fl('tax_group', 'Tax Group')}
                placeholder={fl('tax_group_placeholder', 'Select tax group')}
                url="/api/tax-groups"
            />
            <ItemNotesField />
        </ItemFormDialogShell>
    );
}
