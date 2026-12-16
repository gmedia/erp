'use client';

import { Plus, Trash2 } from 'lucide-react';
import { useFieldArray, useFormContext, useWatch } from 'react-hook-form';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { ChunkedFileInput } from '@/components/common/ChunkedFileInput';
import { DatePickerField } from '@/components/common/DatePickerField';
import { InputField } from '@/components/common/InputField';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import { type ChunkedUploadResult } from '@/hooks/useChunkedUpload';
import {
    type ExpenseClaimFormData,
    type ExpenseClaimLineFormData,
} from '@/types/treasury';
import {
    formatTreasuryAmount,
    sumMoney,
    todayIso,
} from '@/utils/treasury-helpers';

export const EXPENSE_RECEIPT_PURPOSE = 'expense_receipt';

export const emptyExpenseLine = (): ExpenseClaimLineFormData => ({
    expense_category_id: '',
    expense_date: todayIso(),
    description: '',
    amount: '',
    requires_receipt: false,
    receipt_upload: null,
});

type CategoryOption = {
    id: number;
    requires_receipt?: boolean;
} & Record<string, string | number | boolean | null | undefined>;

function LineReceipt({ index }: Readonly<{ index: number }>) {
    const { t } = useTranslation();
    const { control, setValue } = useFormContext<ExpenseClaimFormData>();
    const upload = useWatch({ control, name: `lines.${index}.receipt_upload` });
    const required = useWatch({
        control,
        name: `lines.${index}.requires_receipt`,
    });

    return (
        <div className="space-y-1 md:col-span-2">
            <p className="text-sm font-medium">
                {required
                    ? t('form_fields.expense_claims.receipt_required')
                    : t('form_fields.expense_claims.receipt')}
            </p>
            <ChunkedFileInput
                purpose={EXPENSE_RECEIPT_PURPOSE}
                value={upload}
                accept="application/pdf,image/jpeg,image/png"
                maxMb={5}
                hint={t('form_fields.expense_claims.receipt_hint')}
                onChange={(result: ChunkedUploadResult | null) =>
                    setValue(`lines.${index}.receipt_upload`, result, {
                        shouldDirty: true,
                        shouldValidate: true,
                    })
                }
            />
            <ReceiptError index={index} />
        </div>
    );
}

/** Pesan galat kwitansi (komponen unggah, bukan input form): dibaca dari state form. */
function ReceiptError({ index }: Readonly<{ index: number }>) {
    const { t } = useTranslation();
    const {
        formState: { errors },
    } = useFormContext<ExpenseClaimFormData>();
    const message = errors.lines?.[index]?.receipt_upload?.message;

    if (!message) {
        return null;
    }

    return (
        <p role="alert" className="text-sm text-destructive-foreground">
            {t(message)}
        </p>
    );
}

/**
 * Editor baris beban klaim: kategori (menentukan wajib kwitansi), tanggal, uraian, nominal, dan
 * kwitansi lewat `ChunkedFileInput` (chunk upload, form hanya menyimpan token). Total diperbarui langsung.
 */
export function ExpenseClaimLinesEditor() {
    const { t } = useTranslation();
    const { control, setValue, formState } =
        useFormContext<ExpenseClaimFormData>();
    const { fields, append, remove } = useFieldArray({
        control,
        name: 'lines',
    });
    const lines = useWatch({ control, name: 'lines' });
    const currency = useWatch({ control, name: 'currency' }) || 'IDR';
    const total = sumMoney((lines ?? []).map((line) => line.amount));

    return (
        <div className="space-y-3 border-t pt-3">
            <div className="flex items-center justify-between">
                <div className="text-sm font-semibold">
                    {t('form_fields.expense_claims.lines')}
                </div>
                <Button
                    type="button"
                    variant="outline"
                    onClick={() => append(emptyExpenseLine())}
                >
                    <Plus className="mr-2 size-4" />
                    {t('form_fields.expense_claims.add_line')}
                </Button>
            </div>

            {fields.map((field, index) => (
                <div
                    key={field.id}
                    data-testid="expense-claim-line"
                    className="grid grid-cols-1 gap-3 rounded-md bg-muted/30 p-3 md:grid-cols-2"
                >
                    <AsyncSelectField<CategoryOption>
                        name={`lines.${index}.expense_category_id`}
                        label={t('form_fields.expense_claims.line_category')}
                        url="/api/expense-categories"
                        placeholder={t(
                            'form_fields.expense_claims.line_category_placeholder',
                        )}
                        labelFn={(item) =>
                            String(item.name ?? item.code ?? item.id)
                        }
                        onItemSelect={(item) =>
                            setValue(
                                `lines.${index}.requires_receipt`,
                                item.requires_receipt === true,
                                { shouldValidate: true },
                            )
                        }
                    />
                    <DatePickerField
                        name={`lines.${index}.expense_date`}
                        label={t('form_fields.expense_claims.line_date')}
                    />
                    <InputField
                        name={`lines.${index}.description`}
                        label={t('form_fields.expense_claims.line_description')}
                    />
                    <InputField
                        name={`lines.${index}.amount`}
                        label={t('form_fields.expense_claims.line_amount')}
                        inputMode="decimal"
                    />
                    <LineReceipt index={index} />
                    <div className="flex justify-end md:col-span-2">
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            disabled={fields.length <= 1}
                            onClick={() => remove(index)}
                        >
                            <Trash2 className="mr-2 size-4" />
                            {t('form_fields.expense_claims.remove_line')}
                        </Button>
                    </div>
                </div>
            ))}

            {formState.errors.lines?.message && (
                <p role="alert" className="text-sm text-destructive-foreground">
                    {t(formState.errors.lines.message)}
                </p>
            )}

            <div className="flex items-center justify-between rounded-md bg-muted/40 p-3 text-sm">
                <span className="font-medium">
                    {t('form_fields.expense_claims.total')}
                </span>
                <span className="font-medium tabular-nums">
                    {formatTreasuryAmount(total, currency)}
                </span>
            </div>
        </div>
    );
}

export function expenseClaimTotal(lines: ExpenseClaimLineFormData[]): string {
    return sumMoney(lines.map((line) => line.amount));
}
