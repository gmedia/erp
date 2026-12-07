'use client';

import {
    LabelText,
    type TranslatableLabel,
} from '@/components/common/TranslatedText';
import { Checkbox } from '@/components/ui/checkbox';
import {
    FormField,
    FormItem,
    FormLabel,
    FormMessage,
} from '@/components/ui/form';
import { Label } from '@/components/ui/label';

export interface CheckboxOption {
    value: string;
    label: string;
    description?: string;
}

interface MultiCheckboxFieldProps {
    name: string;
    label: TranslatableLabel;
    options: readonly CheckboxOption[];
    testId?: string;
}

/** Multi-select checkbox (array string) untuk scope API key dan event webhook. */
export function MultiCheckboxField({
    name,
    label,
    options,
    testId,
}: Readonly<MultiCheckboxFieldProps>) {
    return (
        <FormField
            name={name}
            render={({ field }) => {
                const selected: string[] = Array.isArray(field.value)
                    ? (field.value as string[])
                    : [];
                const toggle = (value: string, checked: boolean) => {
                    const next = checked
                        ? [...selected, value]
                        : selected.filter((item) => item !== value);
                    field.onChange(next);
                };

                return (
                    <FormItem>
                        <FormLabel>
                            <LabelText label={label} />
                        </FormLabel>
                        <div
                            className="grid gap-2 rounded-md border p-3 sm:grid-cols-2"
                            data-testid={testId}
                        >
                            {options.map((option) => {
                                const id = `${name}-${option.value}`;

                                return (
                                    <div
                                        key={option.value}
                                        className="flex items-start gap-2"
                                    >
                                        <Checkbox
                                            id={id}
                                            checked={selected.includes(
                                                option.value,
                                            )}
                                            onCheckedChange={(checked) =>
                                                toggle(
                                                    option.value,
                                                    checked === true,
                                                )
                                            }
                                            className="mt-0.5"
                                        />
                                        <Label
                                            htmlFor={id}
                                            className="flex-col items-start gap-0.5 leading-snug"
                                        >
                                            <span>{option.label}</span>
                                            {option.description ? (
                                                <span className="text-xs font-normal text-muted-foreground">
                                                    {option.description}
                                                </span>
                                            ) : null}
                                        </Label>
                                    </div>
                                );
                            })}
                        </div>
                        <FormMessage />
                    </FormItem>
                );
            }}
        />
    );
}
