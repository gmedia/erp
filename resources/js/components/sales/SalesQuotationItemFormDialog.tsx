'use client';

import { zodResolver } from '@hookform/resolvers/zod';
import { useEffect, useMemo, useRef } from 'react';
import { type Resolver, useForm, useWatch } from 'react-hook-form';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { InputField } from '@/components/common/InputField';
import {
    ItemFormDialogShell,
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
    readonly customerCategoryId?: string;
    readonly showOrderFields?: boolean;
}

const ITEM_TYPE_VALUES = ['stockable', 'service', 'non_stock'] as const;

export function SalesQuotationItemFormDialog({
    open,
    onOpenChange,
    item,
    onSave,
    branchId,
    transactionDate,
    customerCategoryId,
    showOrderFields = false,
}: SalesQuotationItemFormDialogProps) {
    const { t } = useTranslation();
    const fl = (key: string, fallback: string) => {
        const translated = t(`form_fields.sales_quotations.${key}`);
        return translated === `form_fields.sales_quotations.${key}`
            ? fallback
            : translated;
    };
    const resolvePrice = useResolveSalesQuotationPrice();
    const itemTypeOptions = ITEM_TYPE_VALUES.map((value) => ({
        value,
        label: t(`column.item_type_${value}`),
    }));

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
                price_source: 'catalog_default',
                is_tax_inclusive: false,
                discount_percent: 0,
                tax_group_id: '',
                tax_group_label: '',
                tax_percent: 0,
            };
        }

        return { ...item };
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
    const unitId = useWatch({ control: form.control, name: 'unit_id' });
    const quantity = useWatch({ control: form.control, name: 'quantity' });
    const itemType = useWatch({ control: form.control, name: 'item_type' });
    const unitPrice = useWatch({ control: form.control, name: 'unit_price' });
    const priceSource = useWatch({
        control: form.control,
        name: 'price_source',
    });

    // Harga otomatis terakhir dari server. Di-reset setiap dialog dibuka / item berganti,
    // karena komponen ini tetap ter-mount antar buka-tutup.
    const autoPriceRef = useRef<number | null>(null);

    const previousProductRef = useRef<string | undefined>(undefined);

    useEffect(() => {
        if (!open) {
            autoPriceRef.current = null;
            previousProductRef.current = undefined;
            return;
        }
        autoPriceRef.current = item ? Number(item.unit_price) : null;
        previousProductRef.current = item?.product_id
            ? String(item.product_id)
            : undefined;
    }, [open, item]);

    useEffect(() => {
        if (!open) {
            return;
        }
        const livePriceSource = form.getValues('price_source');
        const liveUnitPrice = Number(form.getValues('unit_price'));
        if (
            livePriceSource !== 'manual_override' &&
            autoPriceRef.current !== null &&
            liveUnitPrice !== autoPriceRef.current
        ) {
            form.setValue('price_source', 'manual_override', {
                shouldDirty: true,
            });
        }
    }, [open, unitPrice, priceSource, form]);

    useEffect(() => {
        if (!open) {
            return;
        }
        const currentProductId = form.getValues('product_id');
        const current = currentProductId ? String(currentProductId) : undefined;
        if (
            previousProductRef.current !== undefined &&
            previousProductRef.current !== current &&
            form.getValues('price_source') === 'manual_override'
        ) {
            autoPriceRef.current = null;
            form.setValue('price_source', 'catalog_default', {
                shouldDirty: true,
            });
        }
        previousProductRef.current = current;
    }, [open, productId, form]);

    useEffect(() => {
        if (!open) {
            return;
        }
        if (!productId || itemType === 'service' || itemType === 'non_stock') {
            return;
        }
        if (form.getValues('price_source') === 'manual_override') {
            return;
        }

        let cancelled = false;
        void resolvePrice({
            productId: String(productId),
            unitId: unitId ? String(unitId) : undefined,
            branchId,
            customerCategoryId,
            transactionDate,
            quantity: Number(quantity) || 0,
        }).then((resolved) => {
            if (cancelled || !resolved) {
                return;
            }
            autoPriceRef.current = Number(resolved.unit_price);
            form.setValue('unit_price', Number(resolved.unit_price), {
                shouldDirty: true,
            });
            form.setValue('price_source', resolved.price_source, {
                shouldDirty: true,
            });
            form.setValue('is_tax_inclusive', resolved.is_tax_inclusive, {
                shouldDirty: true,
            });
        });

        return () => {
            cancelled = true;
        };
    }, [
        open,
        productId,
        unitId,
        quantity,
        itemType,
        branchId,
        customerCategoryId,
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
                options={itemTypeOptions}
                placeholder={fl('item_type_placeholder', 'Select item type')}
            />
            <ItemProductUnitFields
                unitScope="product"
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
            <ItemPricingFields hideTaxPercent />
            <AsyncSelectField
                name="tax_group_id"
                label={fl('tax_group', 'Tax Group')}
                placeholder={fl('tax_group_placeholder', 'Select tax group')}
                url="/api/tax-groups?owned=1&is_active=1"
                initialLabel={defaultValues.tax_group_label}
                onItemSelect={(group) => {
                    form.setValue('tax_group_label', String(group.name ?? ''), {
                        shouldDirty: true,
                    });
                    form.setValue('tax_percent', 0, { shouldDirty: true });
                }}
            />
            {showOrderFields ? (
                <>
                    <AsyncSelectField
                        name="account_id"
                        label={fl('revenue_account', 'Revenue Account')}
                        placeholder={fl(
                            'revenue_account_placeholder',
                            'Select revenue account',
                        )}
                        url="/api/accounts"
                        initialLabel={defaultValues.account_label}
                    />
                    <AsyncSelectField
                        name="warehouse_id"
                        label={fl('warehouse', 'Warehouse')}
                        placeholder={fl(
                            'warehouse_placeholder',
                            'Select warehouse',
                        )}
                        url="/api/warehouses"
                        initialLabel={defaultValues.warehouse_label}
                    />
                </>
            ) : null}
        </ItemFormDialogShell>
    );
}
