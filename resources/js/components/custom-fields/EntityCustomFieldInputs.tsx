'use client';

import { DatePickerField } from '@/components/common/DatePickerField';
import { InputField } from '@/components/common/InputField';
import SelectField from '@/components/common/SelectField';
import { SwitchField } from '@/components/common/SwitchField';
import { useTranslation } from '@/contexts/i18n-context';
import type { CustomFieldDefinition } from '@/types/custom-field';
import { memo } from 'react';

function EntityCustomFieldInputsInner({
    definitions,
}: Readonly<{ definitions: CustomFieldDefinition[] }>) {
    const { t } = useTranslation();

    return (
        <>
            {definitions.map((definition) => {
                const name = `custom_fields.${definition.code}`;
                const label = definition.required
                    ? `${definition.label} *`
                    : definition.label;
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
