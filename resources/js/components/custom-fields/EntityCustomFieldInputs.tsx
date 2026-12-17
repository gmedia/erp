'use client';

import { DatePickerField } from '@/components/common/DatePickerField';
import { InputField } from '@/components/common/InputField';
import SelectField from '@/components/common/SelectField';
import { SwitchField } from '@/components/common/SwitchField';
import {
    DerivedFieldValue,
    MultiSelectOptions,
} from '@/components/custom-fields/customFieldValuePrimitives';
import { isCustomFieldVisible } from '@/components/custom-fields/customFieldVisibility';
import {
    FormControl,
    FormField,
    FormItem,
    FormLabel,
    FormMessage,
} from '@/components/ui/form';
import { useTranslation } from '@/contexts/i18n-context';
import type { CustomFieldDefinition } from '@/types/custom-field';
import { memo, useEffect, useRef } from 'react';
import { useFormContext, useWatch } from 'react-hook-form';

function UnregisterField({ name }: Readonly<{ name: string }>) {
    const form = useFormContext();

    useEffect(() => {
        form.unregister(name);
    }, [form, name]);

    return null;
}

function MultiSelectField({
    name,
    label,
    options,
}: Readonly<{ name: string; label: string; options: string[] }>) {
    return (
        <FormField
            name={name}
            render={({ field }) => {
                const selected = Array.isArray(field.value)
                    ? field.value.map(String)
                    : [];
                const toggle = (option: string) => {
                    const next = selected.includes(option)
                        ? selected.filter((value) => value !== option)
                        : [...selected, option];
                    field.onChange(next);
                };

                return (
                    <FormItem>
                        <FormLabel>{label}</FormLabel>
                        <FormControl>
                            <div>
                                <MultiSelectOptions
                                    options={options}
                                    selected={selected}
                                    onToggle={toggle}
                                    testId={`custom-field-multi-${name}`}
                                />
                            </div>
                        </FormControl>
                        <FormMessage />
                    </FormItem>
                );
            }}
        />
    );
}

function EntityCustomFieldInputsInner({
    definitions,
}: Readonly<{ definitions: CustomFieldDefinition[] }>) {
    const { t } = useTranslation();
    const form = useFormContext();
    const customValues = (useWatch({
        control: form.control,
        name: 'custom_fields',
    }) ?? {}) as Record<string, unknown>;
    const initialValuesRef = useRef<Record<string, unknown> | null>(null);

    if (initialValuesRef.current === null) {
        const current = form.getValues('custom_fields');
        initialValuesRef.current =
            current && typeof current === 'object'
                ? { ...(current as Record<string, unknown>) }
                : {};
    }

    return (
        <>
            {definitions.map((definition) => {
                const name = `custom_fields.${definition.code}`;
                const label = definition.required
                    ? `${definition.label} *`
                    : definition.label;

                if (!isCustomFieldVisible(definition, customValues)) {
                    return (
                        <UnregisterField key={definition.code} name={name} />
                    );
                }

                const validation = definition.validation ?? {};

                switch (definition.type) {
                    case 'text':
                        return (
                            <InputField
                                key={definition.code}
                                name={name}
                                label={label}
                            />
                        );
                    case 'number':
                    case 'decimal':
                        return (
                            <InputField
                                key={definition.code}
                                name={name}
                                label={label}
                                inputMode={
                                    definition.type === 'number'
                                        ? 'numeric'
                                        : 'decimal'
                                }
                                hint={
                                    validation.min !== undefined ||
                                    validation.max !== undefined
                                        ? t(
                                              'form_fields.custom_fields.range_hint',
                                              {
                                                  min: String(
                                                      validation.min ?? '-',
                                                  ),
                                                  max: String(
                                                      validation.max ?? '-',
                                                  ),
                                              },
                                          )
                                        : undefined
                                }
                            />
                        );
                    case 'date':
                        return (
                            <DatePickerField
                                key={definition.code}
                                name={name}
                                label={label}
                            />
                        );
                    case 'boolean':
                        return (
                            <SwitchField
                                key={definition.code}
                                name={name}
                                label={label}
                            />
                        );
                    case 'select':
                        return (
                            <SelectField
                                key={definition.code}
                                name={name}
                                label={label}
                                options={(definition.options?.values ?? []).map(
                                    (value) => ({ value, label: value }),
                                )}
                                placeholder={t(
                                    'form_fields.custom_fields.select_placeholder',
                                )}
                            />
                        );
                    case 'multi_select':
                        return (
                            <MultiSelectField
                                key={definition.code}
                                name={name}
                                label={label}
                                options={definition.options?.values ?? []}
                            />
                        );
                    case 'lookup':
                    case 'calculated': {
                        const value =
                            customValues[definition.code] ??
                            initialValuesRef.current?.[definition.code];

                        return (
                            <div key={definition.code} className="grid gap-2">
                                <DerivedFieldValue
                                    definition={definition}
                                    value={value}
                                    label={label}
                                    hint={t(
                                        'form_fields.custom_fields.read_only_hint',
                                    )}
                                />
                                <UnregisterField name={name} />
                            </div>
                        );
                    }
                    default:
                        return null;
                }
            })}
        </>
    );
}

export const EntityCustomFieldInputs = memo(function EntityCustomFieldInputs(
    props: Readonly<{ definitions: CustomFieldDefinition[] }>,
) {
    return <EntityCustomFieldInputsInner {...props} />;
});
