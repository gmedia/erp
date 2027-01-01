'use client';

import { InputField } from '@/components/common/InputField';

interface ItemPricingFieldsProps {
    includeDiscount?: boolean;
    hideTaxPercent?: boolean;
    disableTaxPercent?: boolean;
    disabled?: boolean;
}

export function ItemPricingFields({
    includeDiscount = true,
    hideTaxPercent = false,
    disableTaxPercent = false,
    disabled = false,
}: Readonly<ItemPricingFieldsProps>) {
    return (
        <>
            <div
                className={
                    includeDiscount
                        ? 'grid grid-cols-3 gap-4'
                        : 'grid grid-cols-2 gap-4'
                }
            >
                <InputField
                    name="quantity"
                    label="Quantity"
                    type="number"
                    min={0}
                    step={0.01}
                    placeholder="1"
                    disabled={disabled}
                />
                <InputField
                    name="unit_price"
                    label="Unit Price"
                    type="number"
                    min={0}
                    step={0.01}
                    placeholder="0"
                    disabled={disabled}
                />
                {includeDiscount && (
                    <InputField
                        name="discount_percent"
                        label="Discount %"
                        type="number"
                        min={0}
                        max={100}
                        step={0.01}
                        placeholder="0"
                        disabled={disabled || disableTaxPercent}
                    />
                )}
            </div>
            {!hideTaxPercent && (
                <div className="grid grid-cols-1 gap-4">
                    <InputField
                        name="tax_percent"
                        label="Tax %"
                        type="number"
                        min={0}
                        max={100}
                        step={0.01}
                        placeholder="0"
                        disabled={disabled || disableTaxPercent}
                    />
                </div>
            )}
        </>
    );
}
