'use client';

import { zodResolver } from '@hookform/resolvers/zod';
import { useMemo } from 'react';
import { type Resolver, useForm } from 'react-hook-form';

import { InputField } from '@/components/common/InputField';
import {
    ItemAccountSelectField,
    ItemFormDialogShell,
} from '@/components/common/ItemFormDialog';
import { ItemPricingFields } from '@/components/common/ItemPricingFields';
import {
    ItemSourceLineSelectField,
    type SourceLineOption,
} from '@/components/common/ItemSourceLineSelectField';
import { PurchaseTaxRuleSelectField } from '@/components/common/PurchaseTaxRuleSelectField';
import { TextareaField } from '@/components/common/TextareaField';
import { useTranslation } from '@/contexts/i18n-context';
import { useResetFormOnDefaultValues } from '@/hooks/useResetFormOnDefaultValues';
import { type SupplierBillItemFormData } from '@/types/supplier-bill';
import { translateOr } from '@/utils/i18nFallback';
import { supplierBillItemSchema } from '@/utils/schemas';
import { getSupplierBillItemDefaults } from '@/utils/supplier-bill-item';

function buildPoItemOptionsUrl(
    purchaseOrderUlid: string,
    currentLineId?: string,
    supplierBillId?: string,
): string {
    const params = new URLSearchParams({ for: 'supplier_bill' });

    if (currentLineId) {
        params.set('current_line_id', currentLineId);
    }
    if (supplierBillId) {
        params.set('supplier_bill_id', supplierBillId);
    }

    return `/api/purchase-orders/${purchaseOrderUlid}/item-options?${params.toString()}`;
}

interface SupplierBillItemFormDialogProps {
    readonly open: boolean;
    readonly onOpenChange: (open: boolean) => void;
    readonly item: SupplierBillItemFormData | null;
    readonly onSave: (data: SupplierBillItemFormData) => void;
    /** ULID publik PO (kunci route `item-options`); kosong = tagihan tanpa PO. */
    readonly purchaseOrderUlid?: string;
    readonly supplierBillId?: string;
}

export function SupplierBillItemFormDialog({
    open,
    onOpenChange,
    item,
    onSave,
    purchaseOrderUlid,
    supplierBillId,
}: SupplierBillItemFormDialogProps) {
    const { t } = useTranslation();
    const fl = (key: string, fallback: string) => {
        const translated = t(`form_fields.supplier_bills.${key}`);
        return translated === `form_fields.supplier_bills.${key}`
            ? fallback
            : translated;
    };
    const defaultValues = useMemo(
        () => getSupplierBillItemDefaults(item),
        [item],
    );

    const form = useForm<
        SupplierBillItemFormData,
        unknown,
        SupplierBillItemFormData
    >({
        resolver: zodResolver(supplierBillItemSchema) as Resolver<
            SupplierBillItemFormData,
            unknown,
            SupplierBillItemFormData
        >,
        defaultValues,
    });

    useResetFormOnDefaultValues(form, defaultValues, { enabled: open });
    const selectedTaxRuleId = form.watch('tax_rule_id');

    const applyPurchaseOrderLine = (line: SourceLineOption) => {
        const { description, product_label: previousProduct } =
            form.getValues();
        const options = { shouldDirty: true };

        // Deskripsi yang diketik pengguna tidak ditimpa.
        if (!description || description === previousProduct) {
            form.setValue('description', line.product_name ?? '', options);
        }

        const billable = Number(line.remaining_quantity ?? 0);
        if (billable > 0) {
            form.setValue('quantity', billable, options);
        }
        form.setValue(
            'discount_percent',
            Number(line.discount_percent ?? 0),
            options,
        );
        form.setValue('tax_percent', Number(line.tax_percent ?? 0), options);
        form.setValue(
            'tax_rule_id',
            line.tax_rule_id ? String(line.tax_rule_id) : '',
            options,
        );
        form.setValue(
            'tax_rule_label',
            line.tax_rule_name
                ? `${line.tax_rule_code ?? ''} - ${line.tax_rule_name}`
                : '',
            options,
        );
        // Baris GR dialokasikan ulang oleh 3-way match sesuai baris PO yang baru.
        form.setValue('goods_receipt_item_id', '', options);
    };

    return (
        <ItemFormDialogShell
            open={open}
            onOpenChange={onOpenChange}
            item={item}
            form={form}
            onSave={onSave}
            itemDescription={translateOr(
                t,
                'page.supplier_bills.item_description',
                'bill item',
            )}
        >
            <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                {purchaseOrderUlid && (
                    <div className="md:col-span-2">
                        <ItemSourceLineSelectField<SupplierBillItemFormData>
                            open={open}
                            name="purchase_order_item_id"
                            url={buildPoItemOptionsUrl(
                                purchaseOrderUlid,
                                item?.purchase_order_item_id,
                                supplierBillId,
                            )}
                            label={t('supplier_bills.po_item')}
                            placeholder={t(
                                'supplier_bills.po_item_placeholder',
                            )}
                            emptyHint=""
                            initialId={defaultValues.purchase_order_item_id}
                            initialLabel={
                                defaultValues.purchase_order_item_label
                            }
                            labelName="purchase_order_item_label"
                            onLineSelect={applyPurchaseOrderLine}
                        />
                    </div>
                )}
                <InputField
                    name="description"
                    label={fl('item_description', 'Description')}
                    placeholder={fl(
                        'item_description_placeholder',
                        'Item description',
                    )}
                />
                <ItemAccountSelectField
                    form={form}
                    open={open}
                    name="account_id"
                    labelName="account_label"
                    initialId={defaultValues.account_id}
                    initialLabel={defaultValues.account_label}
                />
                <PurchaseTaxRuleSelectField
                    initialLabel={defaultValues.tax_rule_label}
                />
                <ItemPricingFields
                    disableTaxPercent={Boolean(selectedTaxRuleId)}
                />
            </div>

            <TextareaField
                name="notes"
                label={fl('item_notes', 'Notes')}
                placeholder={fl('item_notes_placeholder', 'Item notes')}
                rows={2}
            />
        </ItemFormDialogShell>
    );
}
