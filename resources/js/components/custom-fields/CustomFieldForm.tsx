'use client';

import { memo, useEffect, useMemo, useState } from 'react';
import { useFormContext } from 'react-hook-form';

import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import SelectField from '@/components/common/SelectField';
import { SwitchField } from '@/components/common/SwitchField';
import {
    buildCustomFieldV2Payload,
    CUSTOM_FIELD_LOOKUP_ATTRIBUTES,
    customFieldV2FormSchema,
    getCustomFieldV2FormDefaults,
    type CustomFieldV2FormValues,
} from '@/components/custom-fields/customFieldFormModel';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import axios from '@/lib/axios';
import {
    CUSTOM_FIELD_ENTITIES,
    CUSTOM_FIELD_TYPES,
    CUSTOM_FIELD_VALIDATION_KEYS,
    CUSTOM_FIELD_VISIBILITY_OPERATORS,
    type CustomFieldDefinition,
    type CustomFieldDefinitionPayload,
    type CustomFieldType,
} from '@/types/custom-field';
import { useQuery } from '@tanstack/react-query';
import { ArrowDown, ArrowUp, Plus, Trash2 } from 'lucide-react';

interface CustomFieldFormProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: CustomFieldDefinition | null;
    onSubmit: (payload: CustomFieldDefinitionPayload) => void;
    isLoading?: boolean;
}

function useSiblingDefinitions(entity: string): CustomFieldDefinition[] {
    const { data } = useQuery<CustomFieldDefinition[]>({
        queryKey: ['custom-field-definitions', 'siblings', entity],
        enabled: entity !== '',
        staleTime: 30_000,
        queryFn: async () => {
            const response = await axios.get('/api/custom-field-definitions', {
                params: { entity, per_page: 100 },
            });

            return (response.data.data ?? []) as CustomFieldDefinition[];
        },
    });

    return useMemo(() => data ?? [], [data]);
}

function OptionsEditor() {
    const { t } = useTranslation();
    const form = useFormContext<CustomFieldV2FormValues>();
    const [draft, setDraft] = useState('');

    const values = form.watch('options');

    const addOption = () => {
        const value = draft.trim();
        if (value === '') {
            return;
        }
        form.setValue('options', [...values, value], {
            shouldValidate: true,
        });
        setDraft('');
    };

    const removeAt = (index: number) => {
        form.setValue(
            'options',
            values.filter((_, i) => i !== index),
            { shouldValidate: true },
        );
    };

    const moveBy = (index: number, delta: number) => {
        const target = index + delta;
        if (target < 0 || target >= values.length) {
            return;
        }
        const next = [...values];
        const current = next[index] ?? '';
        next[index] = next[target] ?? '';
        next[target] = current;
        form.setValue('options', next, { shouldValidate: true });
    };

    return (
        <div className="flex flex-col gap-2" data-testid="custom-field-options">
            <span className="text-sm font-medium">
                {t('form_fields.custom_fields.options')}
            </span>
            <ul className="flex flex-col gap-1">
                {values.map((value, index) => (
                    <li
                        key={`${value}-${index}`}
                        className="flex items-center gap-2 rounded-md bg-muted/30 px-2 py-1"
                        data-testid="custom-field-option-row"
                    >
                        <span className="flex-1 truncate text-sm">{value}</span>
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            aria-label={t('form_fields.custom_fields.move_up')}
                            onClick={() => moveBy(index, -1)}
                            disabled={index === 0}
                        >
                            <ArrowUp className="size-4" />
                        </Button>
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            aria-label={t(
                                'form_fields.custom_fields.move_down',
                            )}
                            onClick={() => moveBy(index, 1)}
                            disabled={index === values.length - 1}
                        >
                            <ArrowDown className="size-4" />
                        </Button>
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            aria-label={t(
                                'form_fields.custom_fields.remove_option',
                            )}
                            onClick={() => removeAt(index)}
                        >
                            <Trash2 className="size-4" />
                        </Button>
                    </li>
                ))}
            </ul>
            <div className="flex items-center gap-2">
                <Input
                    type="text"
                    value={draft}
                    onChange={(event) => setDraft(event.target.value)}
                    onKeyDown={(event) => {
                        if (event.key === 'Enter') {
                            event.preventDefault();
                            addOption();
                        }
                    }}
                    placeholder={t(
                        'form_fields.custom_fields.option_placeholder',
                    )}
                    className="flex-1"
                    aria-label={t(
                        'form_fields.custom_fields.option_placeholder',
                    )}
                />
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={addOption}
                >
                    <Plus className="size-4" />
                    {t('form_fields.custom_fields.add_option')}
                </Button>
            </div>
            {form.formState.errors.options?.message && (
                <p className="text-sm text-destructive-foreground">
                    {t(String(form.formState.errors.options.message))}
                </p>
            )}
        </div>
    );
}

const LOOKUP_ATTRIBUTE_ACRONYMS = new Set(['id', 'gr', 'po']);

/** Label atribut lookup manusiawi; nilai satu kata dipertahankan apa adanya. */
function humanizeLookupAttribute(attribute: string): string {
    if (!attribute.includes('_')) {
        return attribute;
    }

    return attribute
        .split('_')
        .map((part) =>
            LOOKUP_ATTRIBUTE_ACRONYMS.has(part.toLowerCase())
                ? part.toUpperCase()
                : part.charAt(0).toUpperCase() + part.slice(1),
        )
        .join(' ');
}

function LookupFields({
    siblings,
}: Readonly<{ siblings: CustomFieldDefinition[] }>) {
    const { t } = useTranslation();
    const form = useFormContext<CustomFieldV2FormValues>();
    const sourceFieldCode = form.watch('source_field_code');

    const relationFields = useMemo(
        () => siblings.filter((definition) => definition.type === 'relation'),
        [siblings],
    );
    const sourceOptions = relationFields.map((definition) => ({
        value: definition.code,
        label: `${definition.label} (${definition.code})`,
    }));
    const selectedSource = relationFields.find(
        (definition) => definition.code === sourceFieldCode,
    );
    const targetEntity = selectedSource?.options?.entity;
    const attributes = targetEntity
        ? (CUSTOM_FIELD_LOOKUP_ATTRIBUTES[targetEntity] ?? [])
        : [];
    const attributesKey = attributes.join('|');

    useEffect(() => {
        const current = form.getValues('target_attribute');
        if (current !== '' && !attributes.includes(current)) {
            form.setValue('target_attribute', '', { shouldValidate: true });
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [sourceFieldCode, attributesKey, form]);

    const attributeOptions = attributes.map((attribute) => ({
        value: attribute,
        label: humanizeLookupAttribute(attribute),
    }));

    return (
        <>
            {relationFields.length === 0 && (
                <p
                    className="text-xs text-muted-foreground"
                    data-testid="custom-field-lookup-empty"
                >
                    {t('form_fields.custom_fields.lookup_source_empty')}
                </p>
            )}
            <SelectField
                name="source_field_code"
                label={t('form_fields.custom_fields.lookup_source')}
                options={sourceOptions}
                placeholder={t(
                    'form_fields.custom_fields.lookup_source_placeholder',
                )}
            />
            <SelectField
                name="target_attribute"
                label={t('form_fields.custom_fields.lookup_attribute')}
                options={attributeOptions}
                placeholder={t(
                    'form_fields.custom_fields.lookup_attribute_placeholder',
                )}
                disabled={attributeOptions.length === 0}
            />
        </>
    );
}

function VisibilityFields({
    siblings,
    definitionCode,
}: Readonly<{
    siblings: CustomFieldDefinition[];
    definitionCode?: string;
}>) {
    const { t } = useTranslation();
    const form = useFormContext<CustomFieldV2FormValues>();
    const enabled = form.watch('has_visibility');
    const operator = form.watch('visibility_operator');

    const controllingOptions = siblings
        .filter((definition) => definition.code !== definitionCode)
        .map((definition) => ({
            value: definition.code,
            label: `${definition.label} (${definition.code})`,
        }));
    const operatorOptions = CUSTOM_FIELD_VISIBILITY_OPERATORS.map((value) => ({
        value,
        label: t(`form_fields.custom_fields.visibility_operator_${value}`),
    }));

    return (
        <>
            <SwitchField
                name="has_visibility"
                label={t('form_fields.custom_fields.show_conditionally')}
            />
            {enabled && (
                <>
                    <SelectField
                        name="visibility_field_code"
                        label={t('form_fields.custom_fields.visibility_field')}
                        options={controllingOptions}
                        placeholder={t(
                            'form_fields.custom_fields.visibility_field_placeholder',
                        )}
                    />
                    <SelectField
                        name="visibility_operator"
                        label={t(
                            'form_fields.custom_fields.visibility_operator',
                        )}
                        options={operatorOptions}
                    />
                    {operator !== 'truthy' && operator !== 'falsy' && (
                        <InputField
                            name="visibility_value"
                            label={t(
                                'form_fields.custom_fields.visibility_value',
                            )}
                            placeholder={t(
                                'form_fields.custom_fields.visibility_value_placeholder',
                            )}
                            hint={
                                operator === 'in'
                                    ? t(
                                          'form_fields.custom_fields.visibility_value_hint',
                                      )
                                    : undefined
                            }
                        />
                    )}
                </>
            )}
        </>
    );
}

function CustomFieldFormFields({
    isEdit,
    type,
    definitionCode,
}: Readonly<{
    isEdit: boolean;
    type: CustomFieldType;
    definitionCode?: string;
}>) {
    const { t } = useTranslation();
    const form = useFormContext<CustomFieldV2FormValues>();
    const entity = form.watch('entity');
    const siblings = useSiblingDefinitions(entity);
    const allowedValidation = CUSTOM_FIELD_VALIDATION_KEYS[type] ?? [];

    const entityOptions = CUSTOM_FIELD_ENTITIES.map((value) => ({
        value,
        label: t(`form_fields.custom_fields.entity_${value}`),
    }));
    const typeOptions = CUSTOM_FIELD_TYPES.map((value) => ({
        value,
        label: t(`form_fields.custom_fields.type_${value}`),
    }));

    return (
        <>
            <SelectField
                name="entity"
                label={t('form_fields.custom_fields.entity')}
                options={entityOptions}
                placeholder={t('form_fields.custom_fields.entity_placeholder')}
                disabled={isEdit}
            />
            <InputField
                name="label"
                label={t('form_fields.custom_fields.label')}
                placeholder={t('form_fields.custom_fields.label_placeholder')}
            />
            <InputField
                name="code"
                label={t('form_fields.custom_fields.code')}
                placeholder={t('form_fields.custom_fields.code_placeholder')}
                hint={t('form_fields.custom_fields.code_hint')}
                disabled={isEdit}
            />
            <SelectField
                name="type"
                label={t('form_fields.custom_fields.type')}
                options={typeOptions}
                disabled={isEdit}
            />

            {(type === 'select' || type === 'multi_select') && (
                <OptionsEditor />
            )}

            {type === 'relation' && (
                <SelectField
                    name="relation_entity"
                    label={t('form_fields.custom_fields.relation_entity')}
                    options={entityOptions}
                    placeholder={t(
                        'form_fields.custom_fields.entity_placeholder',
                    )}
                />
            )}

            {type === 'lookup' && <LookupFields siblings={siblings} />}

            {type === 'calculated' && (
                <>
                    <InputField
                        name="formula"
                        label={t('form_fields.custom_fields.formula')}
                        placeholder={t(
                            'form_fields.custom_fields.formula_placeholder',
                        )}
                        hint={t('form_fields.custom_fields.formula_hint')}
                    />
                    <SelectField
                        name="scale"
                        label={t('form_fields.custom_fields.scale')}
                        options={['0', '1', '2', '3', '4', '5', '6'].map(
                            (value) => ({ value, label: value }),
                        )}
                    />
                </>
            )}

            {allowedValidation.includes('min_length') && (
                <InputField
                    name="min_length"
                    label={t('form_fields.custom_fields.min_length')}
                    inputMode="numeric"
                />
            )}
            {allowedValidation.includes('max_length') && (
                <InputField
                    name="max_length"
                    label={t('form_fields.custom_fields.max_length')}
                    inputMode="numeric"
                />
            )}
            {allowedValidation.includes('min') && (
                <InputField
                    name="min"
                    label={t('form_fields.custom_fields.min')}
                    inputMode="decimal"
                />
            )}
            {allowedValidation.includes('max') && (
                <InputField
                    name="max"
                    label={t('form_fields.custom_fields.max')}
                    inputMode="decimal"
                />
            )}
            {allowedValidation.includes('decimal_places') && (
                <InputField
                    name="decimal_places"
                    label={t('form_fields.custom_fields.decimal_places')}
                    inputMode="numeric"
                />
            )}
            {allowedValidation.includes('min_date') && (
                <InputField
                    name="min_date"
                    label={t('form_fields.custom_fields.min_date')}
                    placeholder="YYYY-MM-DD"
                />
            )}
            {allowedValidation.includes('max_date') && (
                <InputField
                    name="max_date"
                    label={t('form_fields.custom_fields.max_date')}
                    placeholder="YYYY-MM-DD"
                />
            )}

            <VisibilityFields
                siblings={siblings}
                definitionCode={definitionCode}
            />

            <InputField
                name="sort_order"
                label={t('form_fields.custom_fields.sort_order')}
                inputMode="numeric"
            />
            <SwitchField
                name="required"
                label={t('form_fields.custom_fields.required')}
            />
            <SwitchField
                name="is_active"
                label={t('form_fields.custom_fields.is_active')}
            />
        </>
    );
}

function CustomFieldFormInner({
    open,
    onOpenChange,
    entity,
    onSubmit,
    isLoading = false,
}: Readonly<CustomFieldFormProps>) {
    const { t } = useTranslation();
    const form = useEntityForm<CustomFieldV2FormValues, CustomFieldDefinition>({
        schema: customFieldV2FormSchema,
        getDefaults: getCustomFieldV2FormDefaults,
        entity,
    });
    const isEdit = entity !== null && entity !== undefined;
    const type = (form.watch('type') as CustomFieldType) || 'text';

    useEffect(() => {
        if (open) {
            form.reset(getCustomFieldV2FormDefaults(entity));
        }
    }, [open, entity, form]);

    return (
        <EntityForm<CustomFieldV2FormValues, CustomFieldV2FormValues>
            form={form}
            open={open}
            onOpenChange={onOpenChange}
            title={
                isEdit
                    ? t('form_fields.custom_fields.edit_title')
                    : t('form_fields.custom_fields.add_title')
            }
            submitLabel={
                isEdit
                    ? t('form_fields.custom_fields.submit_edit')
                    : t('form_fields.custom_fields.submit_create')
            }
            onSubmit={(values) => onSubmit(buildCustomFieldV2Payload(values))}
            isLoading={isLoading}
        >
            <CustomFieldFormFields
                isEdit={isEdit}
                type={type}
                definitionCode={isEdit ? entity?.code : undefined}
            />
        </EntityForm>
    );
}

export const CustomFieldForm = memo<CustomFieldFormProps>(
    function CustomFieldForm(props) {
        return <CustomFieldFormInner {...props} />;
    },
);
