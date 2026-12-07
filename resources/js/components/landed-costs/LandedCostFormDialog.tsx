'use client';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { DatePickerField } from '@/components/common/DatePickerField';
import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import { NotesTextareaField } from '@/components/common/NotesTextareaField';
import SelectField from '@/components/common/SelectField';
import { LandedCostLinesEditor } from '@/components/landed-costs/LandedCostLinesEditor';
import {
    ALLOCATION_METHOD_OPTIONS,
    buildLandedCostPayload,
    createEmptyLandedCostForm,
    DEFAULT_CURRENCY,
    isForeignCurrency,
    toLandedCostFormValues,
} from '@/components/landed-costs/landed-cost-helpers';
import { useTranslation } from '@/contexts/i18n-context';
import { useResetFormOnDefaultValues } from '@/hooks/useResetFormOnDefaultValues';
import {
    type LandedCost,
    type LandedCostFormValues,
    type LandedCostPayload,
} from '@/types/landed-cost';
import { zodResolver } from '@hookform/resolvers/zod';
import { memo, useEffect, useMemo } from 'react';
import { type Resolver, useForm, useWatch } from 'react-hook-form';
import { z } from 'zod';

const lineSchema = z.object({
    cost_type: z.string().min(1),
    description: z.string().trim().min(1),
    supplier_id: z.string(),
    supplier_label: z.string(),
    supplier_bill_id: z.string(),
    supplier_bill_label: z.string(),
    credit_account_id: z.string().min(1),
    credit_account_label: z.string(),
    amount: z.string().refine((value) => Number(value) > 0, {
        message: 'validation.landed_cost.amount_positive',
    }),
});

const formSchema = z
    .object({
        branch_id: z.string().min(1),
        goods_receipt_id: z.string().min(1),
        cost_date: z.string().min(1),
        allocation_method: z.string().min(1),
        currency: z.string().min(1),
        exchange_rate: z.string(),
        notes: z.string(),
        lines: z.array(lineSchema).min(1),
    })
    .superRefine((values, ctx) => {
        if (
            isForeignCurrency(values.currency) &&
            Number(values.exchange_rate) <= 0
        ) {
            ctx.addIssue({
                code: z.ZodIssueCode.custom,
                path: ['exchange_rate'],
                message: 'validation.landed_cost.fx_rate_positive',
            });
        }
    });

export interface LandedCostFormDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: LandedCost | null;
    defaultBranchId?: string;
    defaultGoodsReceiptId?: string;
    onSubmit: (payload: Partial<LandedCostPayload>) => void;
    isLoading?: boolean;
}

export const LandedCostFormDialog = memo<LandedCostFormDialogProps>(
    function LandedCostFormDialog({
        open,
        onOpenChange,
        entity,
        defaultBranchId = '',
        defaultGoodsReceiptId = '',
        onSubmit,
        isLoading = false,
    }) {
        const { t } = useTranslation();
        const fl = (key: string, fallback: string) => {
            const translated = t(`form_fields.landed_costs.${key}`);
            return translated === `form_fields.landed_costs.${key}`
                ? fallback
                : translated;
        };
        const isEdit = Boolean(entity);
        const defaultValues = useMemo<LandedCostFormValues>(
            () =>
                entity
                    ? toLandedCostFormValues(entity)
                    : {
                          ...createEmptyLandedCostForm(defaultBranchId),
                          goods_receipt_id: defaultGoodsReceiptId,
                      },
            [entity, defaultBranchId, defaultGoodsReceiptId],
        );

        const form = useForm<
            LandedCostFormValues,
            unknown,
            LandedCostFormValues
        >({
            resolver: zodResolver(formSchema) as Resolver<
                LandedCostFormValues,
                unknown,
                LandedCostFormValues
            >,
            defaultValues,
        });

        useResetFormOnDefaultValues(form, defaultValues, { enabled: open });

        const currency = useWatch({ control: form.control, name: 'currency' });
        const showFx = isForeignCurrency(currency ?? '');

        useEffect(() => {
            if (!showFx) {
                form.setValue('exchange_rate', '1', { shouldValidate: false });
            }
        }, [showFx, form]);

        const handleSubmit = (values: LandedCostFormValues) => {
            onSubmit(
                buildLandedCostPayload(values, isEdit ? 'update' : 'create'),
            );
        };

        return (
            <EntityForm<LandedCostFormValues>
                form={form}
                open={open}
                onOpenChange={onOpenChange}
                title={
                    isEdit
                        ? fl('edit_title', 'Edit Landed Cost')
                        : fl('add_title', 'Add Landed Cost')
                }
                onSubmit={handleSubmit}
                isLoading={isLoading}
                submitLabel={isEdit ? t('common.update') : t('common.add')}
                className="sm:max-w-[960px]"
            >
                <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                    <AsyncSelectField
                        name="branch_id"
                        label={fl('branch', 'Branch')}
                        url="/api/branches"
                        placeholder={fl('branch_placeholder', 'Select branch')}
                        initialLabel={entity?.branch?.name}
                        disabled={isEdit}
                    />
                    <AsyncSelectField
                        name="goods_receipt_id"
                        label={fl('goods_receipt', 'Goods Receipt')}
                        url="/api/goods-receipts?status=confirmed"
                        placeholder={fl(
                            'goods_receipt_placeholder',
                            'Select confirmed goods receipt',
                        )}
                        labelFn={(gr: { gr_number?: string }) =>
                            gr.gr_number ?? ''
                        }
                        initialLabel={entity?.goods_receipt?.gr_number}
                        disabled={isEdit}
                    />
                    <DatePickerField
                        name="cost_date"
                        label={fl('cost_date', 'Cost Date')}
                    />
                    <SelectField
                        name="allocation_method"
                        label={fl('allocation_method', 'Allocation Method')}
                        placeholder={fl(
                            'allocation_method_placeholder',
                            'Select allocation method',
                        )}
                        options={ALLOCATION_METHOD_OPTIONS.map((option) => ({
                            value: option.value,
                            label: {
                                key: option.key,
                                fallback: option.fallback,
                            },
                        }))}
                    />
                    <AsyncSelectField
                        name="currency"
                        label={fl('currency', 'Currency')}
                        url="/api/currencies?is_active=1"
                        placeholder={fl(
                            'currency_placeholder',
                            'Select currency',
                        )}
                        labelFn={(item: { code?: string; name?: string }) =>
                            item.code ?? ''
                        }
                        valueFn={(item: { code?: string }) => item.code ?? ''}
                        initialLabel={entity?.currency ?? DEFAULT_CURRENCY}
                    />
                    {showFx && (
                        <InputField
                            name="exchange_rate"
                            label={fl(
                                'exchange_rate',
                                'Exchange Rate (to IDR)',
                            )}
                            type="number"
                            step="0.000001"
                            min="0"
                            placeholder="1"
                        />
                    )}
                    <div className="md:col-span-2">
                        <NotesTextareaField
                            label={fl('notes', 'Notes')}
                            placeholder={fl(
                                'notes_placeholder',
                                'Optional notes',
                            )}
                        />
                    </div>
                </div>

                <LandedCostLinesEditor />
            </EntityForm>
        );
    },
);
