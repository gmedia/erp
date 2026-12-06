'use client';

import { InputField } from '@/components/common/InputField';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import { type SalesOrderFormData } from '@/types/sales-order';
import { Trash2 } from 'lucide-react';
import { useFieldArray, useFormState, type Control } from 'react-hook-form';

interface SalesOrderMilestoneSectionProps {
    readonly control: Control<SalesOrderFormData>;
}

export function SalesOrderMilestoneSection({
    control,
}: Readonly<SalesOrderMilestoneSectionProps>) {
    const { t } = useTranslation();
    const { fields, append, remove } = useFieldArray({
        control,
        name: 'milestones',
    });
    const { errors } = useFormState({ control, name: 'milestones' });
    const milestoneErrorKey =
        errors.milestones?.root?.message ?? errors.milestones?.message;
    const milestoneError = milestoneErrorKey ? t(milestoneErrorKey) : undefined;

    return (
        <div className="space-y-3">
            <div className="flex items-center justify-between">
                <h3 className="text-sm font-medium">
                    {t('form_fields.sales_orders.milestones_title')}
                </h3>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={() =>
                        append({
                            name: '',
                            percentage: 0,
                            amount: 0,
                            due_condition: '',
                        })
                    }
                >
                    {t('form_fields.sales_orders.add_milestone')}
                </Button>
            </div>

            {milestoneError ? (
                <p role="alert" className="text-sm text-destructive">
                    {milestoneError}
                </p>
            ) : null}

            {fields.map((field, index) => (
                <div
                    key={field.id}
                    className="grid grid-cols-1 items-end gap-3 sm:grid-cols-[2fr_1fr_1fr_2fr_auto]"
                >
                    <InputField
                        name={`milestones.${index}.name`}
                        label={t('form_fields.sales_orders.milestone_name')}
                    />
                    <InputField
                        name={`milestones.${index}.percentage`}
                        type="number"
                        label={t(
                            'form_fields.sales_orders.milestone_percentage',
                        )}
                    />
                    <InputField
                        name={`milestones.${index}.amount`}
                        type="number"
                        label={t('form_fields.sales_orders.milestone_amount')}
                    />
                    <InputField
                        name={`milestones.${index}.due_condition`}
                        label={t(
                            'form_fields.sales_orders.milestone_due_condition',
                        )}
                    />
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        aria-label={t(
                            'form_fields.sales_orders.remove_milestone',
                        )}
                        onClick={() => remove(index)}
                    >
                        <Trash2 className="size-4" />
                    </Button>
                </div>
            ))}
        </div>
    );
}
