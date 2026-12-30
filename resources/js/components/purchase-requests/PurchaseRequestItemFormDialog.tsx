'use client';

import { zodResolver } from '@hookform/resolvers/zod';
import { useMemo } from 'react';
import { type Resolver, useForm } from 'react-hook-form';
import { z } from 'zod';

import { InputField } from '@/components/common/InputField';
import {
    ItemFormDialogShell,
    ItemNotesField,
    ItemProductUnitFields,
} from '@/components/common/ItemFormDialog';
import { useResetFormOnDefaultValues } from '@/hooks/useResetFormOnDefaultValues';
import { type PurchaseRequestFormData } from '@/types/purchase-request';

const purchaseRequestItemSchema = z.object({
    product_id: z.string().min(1, {
        message: 'validation.purchase_request.product_required',
    }),
    product_label: z.string().optional(),
    unit_id: z.string().min(1, {
        message: 'validation.purchase_request.unit_required',
    }),
    unit_label: z.string().optional(),
    quantity: z.coerce.number().gt(0, {
        message: 'validation.purchase_request.quantity_gt_zero',
    }),
    estimated_unit_price: z.coerce.number().min(0).optional().default(0),
    notes: z.string().optional(),
});

type PurchaseRequestItemFormData = PurchaseRequestFormData['items'][number];

interface PurchaseRequestItemFormDialogProps {
    readonly open: boolean;
    readonly onOpenChange: (open: boolean) => void;
    readonly item: PurchaseRequestItemFormData | null;
    readonly onSave: (data: PurchaseRequestItemFormData) => void;
}

export function PurchaseRequestItemFormDialog({
    open,
    onOpenChange,
    item,
    onSave,
}: PurchaseRequestItemFormDialogProps) {
    const defaultValues = useMemo<PurchaseRequestItemFormData>(() => {
        if (!item) {
            return {
                product_id: '',
                product_label: '',
                unit_id: '',
                unit_label: '',
                quantity: 1,
                estimated_unit_price: 0,
                notes: '',
            };
        }

        return {
            product_id: item.product_id || '',
            product_label: item.product_label || '',
            unit_id: item.unit_id || '',
            unit_label: item.unit_label || '',
            quantity: Number(item.quantity || 0),
            estimated_unit_price: Number(item.estimated_unit_price || 0),
            notes: item.notes || '',
        };
    }, [item]);

    const form = useForm<
        PurchaseRequestItemFormData,
        unknown,
        PurchaseRequestItemFormData
    >({
        resolver: zodResolver(purchaseRequestItemSchema) as Resolver<
            PurchaseRequestItemFormData,
            unknown,
            PurchaseRequestItemFormData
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
            itemDescription="purchase request item"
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
                <InputField
                    name="quantity"
                    label={{
                        key: 'form_fields.purchase_requests.item_quantity',
                        fallback: 'Quantity',
                    }}
                    type="number"
                    min={0}
                    step="any"
                    placeholder="1"
                />
                <InputField
                    name="estimated_unit_price"
                    label={{
                        key: 'form_fields.purchase_requests.item_estimated_unit_price',
                        fallback: 'Est. Unit Price',
                    }}
                    type="number"
                    min={0}
                    step="any"
                    placeholder="0"
                />
            </div>

            <ItemNotesField />
        </ItemFormDialogShell>
    );
}
