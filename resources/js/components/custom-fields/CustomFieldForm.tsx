'use client';

import { memo, useEffect, useState } from 'react';
import { useFormContext } from 'react-hook-form';

import EntityForm from '@/components/common/EntityForm';
import { InputField } from '@/components/common/InputField';
import SelectField from '@/components/common/SelectField';
import { SwitchField } from '@/components/common/SwitchField';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityForm } from '@/hooks/useEntityForm';
import {
    CUSTOM_FIELD_ENTITIES,
    CUSTOM_FIELD_TYPES,
    CUSTOM_FIELD_VALIDATION_KEYS,
    type CustomFieldDefinition,
    type CustomFieldDefinitionPayload,
    type CustomFieldType,
} from '@/types/custom-field';
import {
    buildCustomFieldPayload,
    getCustomFieldFormDefaults,
} from '@/utils/custom-field-form';
import {
    customFieldFormSchema,
    type CustomFieldFormValues,
} from '@/utils/custom-field-schemas';
import { Plus, Trash2 } from 'lucide-react';

interface CustomFieldFormProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    entity?: CustomFieldDefinition | null;
    onSubmit: (payload: CustomFieldDefinitionPayload) => void;
    isLoading?: boolean;
}

function OptionsEditor() {
    const { t } = useTranslation();
    const form = useFormContext<CustomFieldFormValues>();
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
                        className="flex items-center gap-2 rounded-md border px-2 py-1"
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
                            ↑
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
                            ↓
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
                <input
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
                    className="h-9 flex-1 rounded-md border bg-background px-3 text-sm"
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

function CustomFieldFormFields({
    isEdit,
    type,
}: Readonly<{ isEdit: boolean; type: CustomFieldType }>) {
    const { t } = useTranslation();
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

            {type === 'select' && <OptionsEditor />}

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
    const form = useEntityForm<CustomFieldFormValues, CustomFieldDefinition>({
        schema: customFieldFormSchema,
        getDefaults: getCustomFieldFormDefaults,
        entity,
    });
    const isEdit = entity !== null && entity !== undefined;
    const type = (form.watch('type') as CustomFieldType) || 'text';

    useEffect(() => {
        if (open) {
            form.reset(getCustomFieldFormDefaults(entity));
        }
    }, [open, entity, form]);

    return (
        <EntityForm<CustomFieldFormValues, CustomFieldFormValues>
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
            onSubmit={(values) => onSubmit(buildCustomFieldPayload(values))}
            isLoading={isLoading}
        >
            <CustomFieldFormFields isEdit={isEdit} type={type} />
        </EntityForm>
    );
}

export const CustomFieldForm = memo<CustomFieldFormProps>(
    function CustomFieldForm(props) {
        return <CustomFieldFormInner {...props} />;
    },
);
