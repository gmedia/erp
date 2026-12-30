'use client';

import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTranslation } from '@/contexts/i18n-context';
import { type ProductVariantOption } from '@/types/product';
import { Plus, Trash2, X } from 'lucide-react';
import { useId, useState } from 'react';

const MAX_OPTIONS = 3;
const MAX_VALUES = 20;
const MAX_TEXT_LENGTH = 50;

type OptionRowProps = {
    option: ProductVariantOption;
    number: number;
    onChange: (option: ProductVariantOption) => void;
    onRemove?: () => void;
};

function OptionRow({
    option,
    number,
    onChange,
    onRemove,
}: Readonly<OptionRowProps>) {
    const { t } = useTranslation();
    const id = useId();
    const [draft, setDraft] = useState('');

    const addValue = () => {
        const value = draft.trim();
        const isListed = option.values.some(
            (existing) => existing.toLowerCase() === value.toLowerCase(),
        );
        setDraft('');

        if (value !== '' && !isListed && option.values.length < MAX_VALUES) {
            onChange({ ...option, values: [...option.values, value] });
        }
    };

    return (
        <div
            data-testid="product-variant-option"
            className="grid gap-3 sm:grid-cols-[10rem_minmax(0,1fr)_auto]"
        >
            <div className="grid content-start gap-2">
                <Label htmlFor={`${id}-name`}>
                    {t('products.variant_option_name')} {number}
                </Label>
                <Input
                    id={`${id}-name`}
                    value={option.name}
                    maxLength={MAX_TEXT_LENGTH}
                    placeholder={t('products.variant_option_placeholder')}
                    onChange={(event) =>
                        onChange({ ...option, name: event.target.value })
                    }
                />
            </div>
            <div className="grid content-start gap-2">
                <Label htmlFor={`${id}-values`}>
                    {t('products.variant_values')}
                </Label>
                <div className="flex gap-2">
                    <Input
                        id={`${id}-values`}
                        value={draft}
                        maxLength={MAX_TEXT_LENGTH}
                        disabled={option.values.length >= MAX_VALUES}
                        placeholder={t('products.variant_values_placeholder')}
                        onChange={(event) => setDraft(event.target.value)}
                        onBlur={addValue}
                        onKeyDown={(event) => {
                            if (event.key === 'Enter') {
                                event.preventDefault();
                                addValue();
                            }
                        }}
                    />
                    <Button
                        type="button"
                        variant="outline"
                        size="icon"
                        className="shrink-0"
                        aria-label={t('products.variant_value_add')}
                        onClick={addValue}
                    >
                        <Plus className="size-4" />
                    </Button>
                </div>
                {option.values.length > 0 && (
                    <div className="flex flex-wrap gap-1.5">
                        {option.values.map((value) => (
                            <Badge
                                key={value}
                                variant="secondary"
                                className="max-w-full pr-0.5"
                            >
                                <span className="truncate">{value}</span>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    className="size-5"
                                    aria-label={t(
                                        'products.variant_value_remove',
                                        { value },
                                    )}
                                    onClick={() =>
                                        onChange({
                                            ...option,
                                            values: option.values.filter(
                                                (item) => item !== value,
                                            ),
                                        })
                                    }
                                >
                                    <X className="size-3" />
                                </Button>
                            </Badge>
                        ))}
                    </div>
                )}
            </div>
            {onRemove && (
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    className="sm:mt-5.5"
                    aria-label={t('products.variant_option_remove')}
                    onClick={onRemove}
                >
                    <Trash2 className="size-4" />
                </Button>
            )}
        </div>
    );
}

type ProductVariantOptionsEditorProps = {
    options: ProductVariantOption[];
    onChange: (options: ProductVariantOption[]) => void;
    /** Grup yang sudah ada: jumlah opsinya tetap, hanya nama dan nilainya yang bisa diubah. */
    isCountFixed: boolean;
};

export function ProductVariantOptionsEditor({
    options,
    onChange,
    isCountFixed,
}: Readonly<ProductVariantOptionsEditorProps>) {
    const { t } = useTranslation();

    return (
        <div className="space-y-4">
            {options.map((option, index) => (
                <OptionRow
                    // Opsi tidak punya id; jumlahnya ikut di key supaya teks yang belum ditambahkan tidak pindah baris.
                    key={`${options.length}-${index}`}
                    option={option}
                    number={index + 1}
                    onChange={(changed) =>
                        onChange(
                            options.map((item, position) =>
                                position === index ? changed : item,
                            ),
                        )
                    }
                    onRemove={
                        isCountFixed || options.length === 1
                            ? undefined
                            : () =>
                                  onChange(
                                      options.filter(
                                          (_, position) => position !== index,
                                      ),
                                  )
                    }
                />
            ))}
            {!isCountFixed && options.length < MAX_OPTIONS && (
                <Button
                    type="button"
                    variant="outline"
                    onClick={() =>
                        onChange([...options, { name: '', values: [] }])
                    }
                >
                    <Plus className="size-4" />
                    {t('products.variant_option_add')}
                </Button>
            )}
        </div>
    );
}
