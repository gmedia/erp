'use client';

import { zodResolver } from '@hookform/resolvers/zod';
import { useMemo } from 'react';
import { type Resolver, useForm } from 'react-hook-form';
import { z } from 'zod';

import {
    ItemFormDialogShell,
    ItemNotesField,
    ItemProductUnitFields,
} from '@/components/common/ItemFormDialog';
import { ItemPricingFields } from '@/components/common/ItemPricingFields';
import { PurchaseTaxRuleSelectField } from '@/components/common/PurchaseTaxRuleSelectField';
import { useResetFormOnDefaultValues } from '@/hooks/useResetFormOnDefaultValues';
import { type PurchaseOrderFormData } from '@/types/purchase-order';

const purchaseOrderItemSchema = z.object({
    purchase_request_item_id: z.string().optional(),
    product_id: z
        .string()
        .min(1, { message: 'validation.purchase_order.product_required' }),
    product_label: z.string().optional(),
    unit_id: z
        .string()
        .min(1, { message: 'validation.purchase_order.unit_required' }),
    unit_label: z.string().optional(),
    quantity: z.coerce
        .number()
        .gt(0, { message: 'validation.purchase_order.quantity_gt_zero' }),
    unit_price: z.coerce
        .number()
        .min(0, { message: 'validation.purchase_order.unit_price_min_zero' }),
    discount_percent: z.coerce.number().min(0).max(100).optional().default(0),
    tax_percent: z.coerce.number().min(0).max(100).optional().default(0),
    tax_rule_id: z.string().optional(),
    tax_rule_label: z.string().optional(),
    notes: z.string().optional(),
});

type PurchaseOrderItemFormData = PurchaseOrderFormData['items'][number];

interface PurchaseOrderItemFormDialogProps {
    readonly open: boolean;
    readonly onOpenChange: (open: boolean) => void;
    readonly item: PurchaseOrderItemFormData | null;
    readonly onSave: (data: PurchaseOrderItemFormData) => void;
}

export function PurchaseOrderItemFormDialog({
    open,
    onOpenChange,
    item,
    onSave,
}: PurchaseOrderItemFormDialogProps) {
    const defaultValues = useMemo<PurchaseOrderItemFormData>(() => {
        if (!item) {
            return {
                purchase_request_item_id: '',
                product_id: '',
                product_label: '',
                unit_id: '',
                unit_label: '',
                quantity: 1,
                unit_price: 0,
                discount_percent: 0,
                tax_percent: 0,
                tax_rule_id: '',
                tax_rule_label: '',
                notes: '',
            };
        }

        return {
            purchase_request_item_id: item.purchase_request_item_id || '',
            product_id: item.product_id || '',
            product_label: item.product_label || '',
            unit_id: item.unit_id || '',
            unit_label: item.unit_label || '',
            quantity: Number(item.quantity || 0),
            unit_price: Number(item.unit_price || 0),
            discount_percent: Number(item.discount_percent || 0),
            tax_percent: Number(item.tax_percent || 0),
            tax_rule_id: item.tax_rule_id || '',
            tax_rule_label: item.tax_rule_label || '',
            notes: item.notes || '',
        };
    }, [item]);

    const form = useForm<
        PurchaseOrderItemFormData,
        unknown,
        PurchaseOrderItemFormData
    >({
        resolver: zodResolver(purchaseOrderItemSchema) as Resolver<
            PurchaseOrderItemFormData,
            unknown,
            PurchaseOrderItemFormData
        >,
        defaultValues,
    });

    useResetFormOnDefaultValues(form, defaultValues, { enabled: open });
    const selectedTaxRuleId = form.watch('tax_rule_id');

    return (
        <ItemFormDialogShell
            open={open}
            onOpenChange={onOpenChange}
            item={item}
            form={form}
            onSave={onSave}
            itemDescription="purchase order item"
        >
            <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                <ItemProductUnitFields
                    unitScope="product"
                    form={form}
                    open={open}
                    productInitialId={defaultValues.product_id}
                    productInitialLabel={defaultValues.product_label}
                    unitInitialId={defaultValues.unit_id}
                    unitInitialLabel={defaultValues.unit_label}
                />
                <PurchaseTaxRuleSelectField
                    initialLabel={defaultValues.tax_rule_label}
                />
                <ItemPricingFields
                    disableTaxPercent={Boolean(selectedTaxRuleId)}
                />
            </div>

            <ItemNotesField />
        </ItemFormDialogShell>
    );
}
