'use client';

import AsyncSelectField from '@/components/common/AsyncSelectField';
import { InputField } from '@/components/common/InputField';
import SelectField from '@/components/common/SelectField';
import {
    COST_TYPE_OPTIONS,
    EMPTY_LINE,
    computeBaseTotal,
    formatLandedCostAmount,
    isForeignCurrency,
    sumLandedCostLines,
} from '@/components/landed-costs/landed-cost-helpers';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import { type LandedCostLineFormValue } from '@/types/landed-cost';
import { Plus, Trash2 } from 'lucide-react';
import { useFieldArray, useFormContext, useWatch } from 'react-hook-form';

type LinesFormShape = {
    lines: LandedCostLineFormValue[];
    currency: string;
    exchange_rate: string;
};

const formatMoney = formatLandedCostAmount;

export function LandedCostLinesEditor({
    locked = false,
}: Readonly<{ locked?: boolean }>) {
    const { t } = useTranslation();
    const { control } = useFormContext<LinesFormShape>();
    const { fields, append, remove } = useFieldArray({
        control,
        name: 'lines',
    });
    const lines = useWatch({ control, name: 'lines' });
    const currency = useWatch({ control, name: 'currency' }) ?? 'IDR';
    const exchangeRate = useWatch({ control, name: 'exchange_rate' }) ?? '1';

    const fl = (key: string, fallback: string) => {
        const translated = t(`form_fields.landed_costs.${key}`);
        return translated === `form_fields.landed_costs.${key}`
            ? fallback
            : translated;
    };

    const total = sumLandedCostLines(lines ?? []);
    const baseTotal = computeBaseTotal(total, currency, exchangeRate);
    const showBase = isForeignCurrency(currency);

    return (
        <div className="space-y-3 border-t pt-4">
            <div className="flex items-center justify-between">
                <div className="text-sm font-semibold">
                    {fl('lines', 'Cost Lines')}
                </div>
                <Button
                    type="button"
                    variant="outline"
                    disabled={locked}
                    onClick={() => append({ ...EMPTY_LINE })}
                >
                    <Plus className="mr-2 h-4 w-4" />
                    {fl('add_line', 'Add cost line')}
                </Button>
            </div>

            <div className="space-y-3">
                {fields.map((field, index) => (
                    <div
                        key={field.id}
                        className="grid grid-cols-1 gap-3 rounded-md border p-3 md:grid-cols-2"
                    >
                        <SelectField
                            name={`lines.${index}.cost_type`}
                            label={fl('line_cost_type', 'Cost Type')}
                            placeholder={fl(
                                'line_cost_type_placeholder',
                                'Select cost type',
                            )}
                            options={COST_TYPE_OPTIONS.map((option) => ({
                                value: option.value,
                                label: {
                                    key: `page.landed_costs.cost_type_${option.value}`,
                                    fallback: option.fallback,
                                },
                            }))}
                            disabled={locked}
                        />
                        <InputField
                            name={`lines.${index}.description`}
                            label={fl('line_description', 'Description')}
                            placeholder={fl(
                                'line_description_placeholder',
                                'e.g. Sea freight',
                            )}
                            disabled={locked}
                        />
                        <AsyncSelectField
                            name={`lines.${index}.supplier_id`}
                            label={fl('line_supplier', 'Supplier')}
                            url="/api/suppliers"
                            placeholder={fl(
                                'line_supplier_placeholder',
                                'Optional supplier',
                            )}
                            initialLabel={lines?.[index]?.supplier_label}
                            disabled={locked}
                        />
                        <AsyncSelectField
                            name={`lines.${index}.supplier_bill_id`}
                            label={fl('line_supplier_bill', 'Supplier Bill')}
                            url="/api/supplier-bills"
                            placeholder={fl(
                                'line_supplier_bill_placeholder',
                                'Optional supplier bill',
                            )}
                            labelFn={(bill: { bill_number?: string }) =>
                                bill.bill_number ?? ''
                            }
                            initialLabel={lines?.[index]?.supplier_bill_label}
                            disabled={locked}
                        />
                        <AsyncSelectField
                            name={`lines.${index}.credit_account_id`}
                            label={fl('line_credit_account', 'Credit Account')}
                            url="/api/accounts?is_active=1&postable=1"
                            placeholder={fl(
                                'line_credit_account_placeholder',
                                'Select account',
                            )}
                            labelFn={(account: {
                                code?: string;
                                name?: string;
                            }) =>
                                [account.code, account.name]
                                    .filter(Boolean)
                                    .join(' - ')
                            }
                            initialLabel={lines?.[index]?.credit_account_label}
                            disabled={locked}
                        />
                        <InputField
                            name={`lines.${index}.amount`}
                            label={fl('line_amount', 'Amount')}
                            type="number"
                            step="0.01"
                            min="0"
                            placeholder="0.00"
                            disabled={locked}
                        />
                        <div className="flex items-end justify-end md:col-span-2">
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                disabled={locked || fields.length <= 1}
                                onClick={() => remove(index)}
                                aria-label={fl('line_remove', 'Remove line')}
                            >
                                <Trash2 className="mr-2 h-4 w-4" />
                                {fl('line_remove', 'Remove line')}
                            </Button>
                        </div>
                    </div>
                ))}
            </div>

            <div className="flex flex-col gap-1 rounded-md bg-muted/40 p-3 text-sm sm:flex-row sm:items-center sm:justify-between">
                <span className="font-medium">{fl('total', 'Total cost')}</span>
                <span className="tabular-nums">
                    {formatMoney(total, currency)}
                    {showBase && (
                        <span className="ml-2 text-muted-foreground">
                            ({fl('total_base', 'Total (IDR)')}:{' '}
                            {formatMoney(baseTotal, 'IDR')})
                        </span>
                    )}
                </span>
            </div>
        </div>
    );
}
