'use client';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import SelectField from '@/components/common/SelectField';
import { TextareaField } from '@/components/common/TextareaField';
import { RATE_TYPE_OPTIONS, RATE_TYPE_TAX } from '@/components/fx/fx-helpers';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import {
    exchangeRateFormSchema,
    type ExchangeRateFormData,
} from '@/utils/schemas';
import type { ExchangeRate } from './ExchangeRateColumns';

interface ExchangeRateFormDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: ExchangeRate | null;
    onSubmit: (data: ExchangeRateFormData) => void;
    isLoading?: boolean;
    /** Admin/`view_all_branches` boleh memilih cabang kosong (Global). */
    canPickGlobal: boolean;
}

/** Kolom immutable setelah dibuat: pasangan mata uang dan jenis kurs. */
const IMMUTABLE_RATE_FIELDS: readonly string[] = [
    'from_currency',
    'to_currency',
    'rate_type',
];

const getDefaults = (entity?: ExchangeRate | null): ExchangeRateFormData => ({
    from_currency: entity?.from_currency ?? '',
    to_currency: entity?.to_currency ?? 'IDR',
    rate_type:
        (entity?.rate_type as ExchangeRateFormData['rate_type']) ??
        RATE_TYPE_TAX,
    rate: entity?.rate ?? '',
    effective_from: entity?.effective_from ?? '',
    effective_to: entity?.effective_to ?? '',
    branch_id: entity?.branch_id ? String(entity.branch_id) : '',
    source: entity?.source ?? '',
    notes: entity?.notes ?? '',
});

export function ExchangeRateFormDialog({
    open,
    onOpenChange,
    entity,
    onSubmit,
    isLoading = false,
    canPickGlobal,
}: Readonly<ExchangeRateFormDialogProps>) {
    const { t } = useTranslation();
    const form = useEntityForm<ExchangeRateFormData, ExchangeRate>({
        schema: exchangeRateFormSchema,
        getDefaults,
        entity,
    });
    const titleKey = entity
        ? 'fx.exchange_rate.edit_title'
        : 'fx.exchange_rate.add_title';

    const handleSubmit = (data: ExchangeRateFormData) => {
        if (!entity) {
            onSubmit(data);

            return;
        }
        // Pasangan mata uang & jenis kurs tidak boleh diubah setelah dibuat (buat kurs baru bila salah).
        onSubmit(
            Object.fromEntries(
                Object.entries(data).filter(
                    ([key]) => !IMMUTABLE_RATE_FIELDS.includes(key),
                ),
            ) as ExchangeRateFormData,
        );
    };

    return (
        <EntityForm
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={t(titleKey)}
            onSubmit={handleSubmit}
            isLoading={isLoading}
            className="sm:max-w-[640px]"
        >
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <InputField
                    name="from_currency"
                    disabled={Boolean(entity)}
                    maxLength={3}
                    label={{
                        key: 'fx.form.from_currency',
                        fallback: 'From Currency',
                    }}
                    placeholder={{
                        key: 'fx.form.currency_placeholder',
                        fallback: 'e.g. USD',
                    }}
                />
                <InputField
                    name="to_currency"
                    disabled={Boolean(entity)}
                    maxLength={3}
                    label={{
                        key: 'fx.form.to_currency',
                        fallback: 'To Currency',
                    }}
                />
            </div>
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <SelectField
                    name="rate_type"
                    disabled={Boolean(entity)}
                    label={{ key: 'fx.form.rate_type', fallback: 'Rate Type' }}
                    options={[...RATE_TYPE_OPTIONS]}
                />
                <InputField
                    name="rate"
                    type="number"
                    step="0.000001"
                    min="0"
                    label={{ key: 'fx.form.rate', fallback: 'Rate (to IDR)' }}
                />
            </div>
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <DatePickerField
                    name="effective_from"
                    label={{
                        key: 'fx.form.effective_from',
                        fallback: 'Effective From',
                    }}
                />
                <DatePickerField
                    name="effective_to"
                    label={{
                        key: 'fx.form.effective_to',
                        fallback: 'Effective To (optional)',
                    }}
                />
            </div>
            <AsyncSelectField
                name="branch_id"
                disabled={Boolean(entity)}
                label={{ key: 'fx.form.branch', fallback: 'Branch' }}
                url="/api/branches"
                initialLabel={entity?.branch?.name ?? undefined}
                placeholder={
                    canPickGlobal
                        ? {
                              key: 'fx.form.branch_global',
                              fallback: 'Global (all branches)',
                          }
                        : {
                              key: 'fx.form.branch_placeholder',
                              fallback: 'Select branch',
                          }
                }
            />
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <InputField
                    name="source"
                    label={{ key: 'fx.form.source', fallback: 'Source' }}
                    placeholder={{
                        key: 'fx.form.source_placeholder',
                        fallback: 'e.g. Central bank',
                    }}
                />
            </div>
            <TextareaField
                name="notes"
                label={{ key: 'fx.form.notes', fallback: 'Notes' }}
            />
        </EntityForm>
    );
}
