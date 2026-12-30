'use client';

import { Plus, Trash2 } from 'lucide-react';
import { useFieldArray, useFormContext } from 'react-hook-form';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { InputField } from '@/components/common/InputField';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import { type Product, type ProductFormData } from '@/types/entity';

type ProductUnitConversionsEditorProps = {
    initial: NonNullable<Product['unit_conversions']>;
};

/** Satuan tambahan produk beserta isinya dalam satuan stok, misalnya 1 dus = 24 buah. */
export function ProductUnitConversionsEditor({
    initial,
}: Readonly<ProductUnitConversionsEditorProps>) {
    const { t } = useTranslation();
    const { control, getValues } = useFormContext<ProductFormData>();
    const { fields, append, remove } = useFieldArray({
        control,
        name: 'unit_conversions',
    });

    return (
        <div className="mt-2 space-y-3 border-t pt-4">
            <div className="flex items-center justify-between gap-3">
                <h3 className="text-sm font-semibold">
                    {t('products.unit_conversions')}
                </h3>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={() => append({ unit_id: '', factor: '' })}
                >
                    <Plus className="size-4" />
                    {t('products.unit_conversion_add')}
                </Button>
            </div>
            <p className="text-sm text-muted-foreground">
                {t('products.unit_conversions_help')}
            </p>
            {fields.map((field, index) => (
                <div
                    key={field.id}
                    data-testid="product-unit-conversion"
                    className="flex items-start gap-3"
                >
                    <AsyncSelectField
                        name={`unit_conversions.${index}.unit_id`}
                        label={t('form_fields.products.unit')}
                        url="/api/units"
                        placeholder={t('form_fields.products.unit_placeholder')}
                        className="min-w-0 flex-1"
                        initialLabel={
                            initial.find(
                                (row) =>
                                    String(row.unit_id) ===
                                    String(
                                        getValues(
                                            `unit_conversions.${index}.unit_id`,
                                        ),
                                    ),
                            )?.unit_name
                        }
                    />
                    <InputField
                        name={`unit_conversions.${index}.factor`}
                        label={t('products.unit_conversion_factor')}
                        inputMode="decimal"
                        placeholder="24"
                        className="min-w-0 flex-1"
                    />
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        className="mt-6 shrink-0"
                        aria-label={t('products.unit_conversion_remove')}
                        onClick={() => remove(index)}
                    >
                        <Trash2 className="size-4" />
                    </Button>
                </div>
            ))}
        </div>
    );
}
