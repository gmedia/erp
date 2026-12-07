'use client';

import { InputField } from '@/components/common/InputField';
import SelectField from '@/components/common/SelectField';
import { BASE_CURRENCY_CODE } from '@/components/fx/fx-helpers';
import { usePermissions } from '@/hooks/usePermissions';
import axiosInstance from '@/lib/axios';
import { useQuery } from '@tanstack/react-query';
import { useEffect } from 'react';
import {
    useController,
    useWatch,
    type Control,
    type FieldValues,
    type Path,
} from 'react-hook-form';

interface ActiveCurrency {
    code: string;
    name: string;
}

interface CurrencySelectFieldProps<TFieldValues extends FieldValues> {
    control: Control<TFieldValues>;
    currencyName: Path<TFieldValues>;
    rateName: Path<TFieldValues>;
    /** Mengunci seluruh field (mata uang + kurs). */
    disabled?: boolean;
    /** Mengunci hanya pemilih mata uang; input kurs tetap dapat diedit. */
    currencyDisabled?: boolean;
}

export function CurrencySelectField<TFieldValues extends FieldValues>({
    control,
    currencyName,
    rateName,
    disabled = false,
    currencyDisabled = false,
}: Readonly<CurrencySelectFieldProps<TFieldValues>>) {
    const { can } = usePermissions();
    const canList = can('currency');

    const { data } = useQuery({
        queryKey: ['currencies', 'active'],
        enabled: canList,
        queryFn: async () => {
            const response = await axiosInstance.get<{
                data: ActiveCurrency[];
            }>('/api/currencies', { params: { is_active: 1, per_page: 100 } });

            return response.data.data;
        },
    });

    const selected = useWatch({ control, name: currencyName }) as
        | string
        | undefined;
    const { field: rateField } = useController({ control, name: rateName });
    const { onChange: onRateChange, value: rateValue } = rateField;

    useEffect(() => {
        if (selected === BASE_CURRENCY_CODE && rateValue) {
            onRateChange('');
        }
    }, [selected, rateValue, onRateChange]);
    const baseOptions = data ?? [
        { code: BASE_CURRENCY_CODE, name: BASE_CURRENCY_CODE },
    ];
    // Tanpa izin `currency` (mis. user ESS-only) daftar tidak dimuat; mata uang terpilih tetap ditampilkan.
    const currencies =
        !canList &&
        selected &&
        !baseOptions.some((currency) => currency.code === selected)
            ? [...baseOptions, { code: selected, name: selected }]
            : baseOptions;
    const options = currencies.map((currency) => ({
        value: currency.code,
        label: `${currency.code} - ${currency.name}`,
    }));

    return (
        <>
            <SelectField
                name={currencyName as string}
                label={{
                    key: 'fx.form.document_currency',
                    fallback: 'Currency',
                }}
                options={options}
                disabled={disabled || currencyDisabled}
            />
            {selected && selected !== BASE_CURRENCY_CODE && (
                <InputField
                    name={rateName as string}
                    type="number"
                    step="0.000001"
                    min="0"
                    disabled={disabled}
                    label={{
                        key: 'fx.form.document_rate',
                        fallback: 'Exchange Rate to IDR (optional)',
                    }}
                    placeholder={{
                        key: 'fx.form.document_rate_placeholder',
                        fallback: 'Leave empty to use the effective rate',
                    }}
                />
            )}
        </>
    );
}
