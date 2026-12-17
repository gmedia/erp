'use client';

import {
    DerivedFieldValue,
    MultiSelectOptions,
} from '@/components/custom-fields/customFieldValuePrimitives';
import { filterVisibleDefinitions } from '@/components/custom-fields/customFieldVisibility';
import { useEntityCustomFieldDefinitions } from '@/components/custom-fields/useEntityCustomFieldDefinitions';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import type {
    CustomFieldDefinition,
    CustomFieldEntity,
} from '@/types/custom-field';
import {
    handleApiError,
    mapFirstValidationErrors,
} from '@/utils/errorHandling';
import { useQuery } from '@tanstack/react-query';
import { useEffect, useState } from 'react';
import { toast } from 'sonner';

interface RecordCustomFieldsPanelProps {
    entity: CustomFieldEntity;
    recordId: number;
    readOnly?: boolean;
    onSaved?: (values: Record<string, unknown>) => void;
    className?: string;
}

interface ValuesResponse {
    data?: {
        values?: Record<string, unknown>;
    };
}

const DERIVED_TYPES = new Set(['lookup', 'calculated']);

function isEmptyValue(value: unknown): boolean {
    return (
        value === null ||
        value === undefined ||
        value === '' ||
        (Array.isArray(value) && value.length === 0)
    );
}

function payloadValue(
    definition: CustomFieldDefinition,
    value: unknown,
): unknown {
    if (definition.type === 'boolean') {
        return value === undefined || value === null ? null : Boolean(value);
    }
    if (definition.type === 'multi_select') {
        if (!Array.isArray(value) || value.length === 0) {
            return null;
        }
        return value.map(String);
    }
    if (typeof value === 'string') {
        const trimmed = value.trim();
        return trimmed === '' ? null : trimmed;
    }
    if (typeof value === 'number') {
        return String(value);
    }
    return value ?? null;
}

function RecordCustomFieldsPanelInner({
    entity,
    recordId,
    readOnly = false,
    onSaved,
    className,
}: Readonly<RecordCustomFieldsPanelProps>) {
    const { t } = useTranslation();
    const { definitions, isEnabled } = useEntityCustomFieldDefinitions(entity);
    const [values, setValues] = useState<Record<string, unknown>>({});
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);

    const valuesQuery = useQuery<Record<string, unknown>>({
        queryKey: ['custom-field-values', entity, recordId],
        enabled: isEnabled && definitions.length > 0 && recordId > 0,
        queryFn: async () => {
            const response = await axios.get<ValuesResponse>(
                `/api/custom-field-values/${entity}/${recordId}`,
            );

            return response.data?.data?.values ?? {};
        },
    });

    useEffect(() => {
        if (valuesQuery.data) {
            setValues(valuesQuery.data);
        }
    }, [valuesQuery.data]);

    if (!isEnabled || definitions.length === 0) {
        return null;
    }

    const visibleDefinitions = filterVisibleDefinitions(definitions, values);
    const editableDefinitions = visibleDefinitions.filter(
        (definition) => !DERIVED_TYPES.has(definition.type),
    );

    const setFieldValue = (code: string, value: unknown) => {
        setValues((previous) => ({ ...previous, [code]: value }));
        setErrors((previous) => {
            if (!(code in previous)) {
                return previous;
            }
            const next = { ...previous };
            delete next[code];
            return next;
        });
    };

    const toggleMultiSelect = (code: string, option: string) => {
        const current = values[code];
        const selected = Array.isArray(current) ? current.map(String) : [];
        const next = selected.includes(option)
            ? selected.filter((value) => value !== option)
            : [...selected, option];
        setFieldValue(code, next);
    };

    const handleSave = async () => {
        const nextErrors: Record<string, string> = {};
        for (const definition of editableDefinitions) {
            if (definition.required && isEmptyValue(values[definition.code])) {
                nextErrors[definition.code] = t(
                    'custom_fields.values_required',
                );
            }
        }
        setErrors(nextErrors);
        if (Object.keys(nextErrors).length > 0) {
            return;
        }

        const payload = editableDefinitions.map((definition) => ({
            code: definition.code,
            value: payloadValue(definition, values[definition.code]),
        }));
        if (payload.length === 0) {
            return;
        }

        setSaving(true);
        try {
            const response = await axios.put<ValuesResponse>(
                `/api/custom-field-values/${entity}/${recordId}`,
                { values: payload },
            );
            const saved = response.data?.data?.values ?? {};
            setValues(saved);
            toast.success(t('custom_fields.values_saved'));
            onSaved?.(saved);
        } catch (error) {
            const mapped = mapFirstValidationErrors(error);
            const fieldErrors: Record<string, string> = {};
            for (const [key, message] of Object.entries(mapped)) {
                if (key.startsWith('values.')) {
                    fieldErrors[key.slice('values.'.length)] = message;
                }
            }
            if (Object.keys(fieldErrors).length > 0) {
                setErrors(fieldErrors);
            }
            handleApiError(error, t('custom_fields.values_save_failed'));
        } finally {
            setSaving(false);
        }
    };

    const renderField = (definition: CustomFieldDefinition) => {
        const code = definition.code;
        const id = `custom-field-${entity}-${recordId}-${code}`;
        const label = definition.required
            ? `${definition.label} *`
            : definition.label;
        const value = values[code];
        const error = errors[code];
        const inputMode =
            definition.type === 'number' || definition.type === 'relation'
                ? 'numeric'
                : definition.type === 'decimal'
                  ? 'decimal'
                  : undefined;

        if (definition.type === 'lookup' || definition.type === 'calculated') {
            return (
                <DerivedFieldValue
                    key={code}
                    definition={definition}
                    value={value}
                    label={label}
                    hint={t('form_fields.custom_fields.read_only_hint')}
                />
            );
        }

        if (definition.type === 'boolean') {
            return (
                <div key={code} className="grid gap-2">
                    <div className="flex items-center justify-between gap-3">
                        <Label htmlFor={id}>{label}</Label>
                        <Switch
                            id={id}
                            checked={Boolean(value)}
                            onCheckedChange={(checked) =>
                                setFieldValue(code, checked)
                            }
                            disabled={readOnly}
                        />
                    </div>
                    {error && (
                        <p className="text-sm text-destructive">{error}</p>
                    )}
                </div>
            );
        }

        if (definition.type === 'select') {
            return (
                <div key={code} className="grid gap-2">
                    <Label htmlFor={id}>{label}</Label>
                    <Select
                        value={
                            typeof value === 'string' && value !== ''
                                ? value
                                : undefined
                        }
                        onValueChange={(next) => setFieldValue(code, next)}
                        disabled={readOnly}
                    >
                        <SelectTrigger id={id} aria-invalid={Boolean(error)}>
                            <SelectValue
                                placeholder={t(
                                    'form_fields.custom_fields.select_placeholder',
                                )}
                            />
                        </SelectTrigger>
                        <SelectContent>
                            {(definition.options?.values ?? []).map(
                                (option) => (
                                    <SelectItem key={option} value={option}>
                                        {option}
                                    </SelectItem>
                                ),
                            )}
                        </SelectContent>
                    </Select>
                    {error && (
                        <p className="text-sm text-destructive">{error}</p>
                    )}
                </div>
            );
        }

        if (definition.type === 'multi_select') {
            const selected = Array.isArray(value) ? value.map(String) : [];
            return (
                <div key={code} className="grid gap-2">
                    <Label>{label}</Label>
                    <MultiSelectOptions
                        options={definition.options?.values ?? []}
                        selected={selected}
                        onToggle={(option) => toggleMultiSelect(code, option)}
                        disabled={readOnly}
                        testId={`record-custom-field-${code}`}
                    />
                    {error && (
                        <p className="text-sm text-destructive">{error}</p>
                    )}
                </div>
            );
        }

        return (
            <div key={code} className="grid gap-2">
                <Label htmlFor={id}>{label}</Label>
                <Input
                    id={id}
                    type={definition.type === 'date' ? 'date' : 'text'}
                    inputMode={inputMode}
                    value={
                        value === null || value === undefined
                            ? ''
                            : String(value)
                    }
                    onChange={(event) =>
                        setFieldValue(code, event.target.value)
                    }
                    readOnly={readOnly}
                    aria-invalid={Boolean(error)}
                />
                {error && <p className="text-sm text-destructive">{error}</p>}
            </div>
        );
    };

    return (
        <div
            className={className ?? 'flex flex-col gap-4'}
            data-testid="record-custom-fields-panel"
        >
            {valuesQuery.isLoading ? (
                <p className="text-sm text-muted-foreground">
                    {t('common.loading')}
                </p>
            ) : (
                <>
                    {visibleDefinitions.map(renderField)}
                    {!readOnly && editableDefinitions.length > 0 && (
                        <div className="flex justify-end">
                            <Button
                                type="button"
                                onClick={handleSave}
                                disabled={saving}
                                data-testid="record-custom-fields-save"
                            >
                                {saving
                                    ? t('custom_fields.values_saving')
                                    : t('custom_fields.values_save')}
                            </Button>
                        </div>
                    )}
                </>
            )}
        </div>
    );
}

export function RecordCustomFieldsPanel(
    props: Readonly<RecordCustomFieldsPanelProps>,
) {
    return <RecordCustomFieldsPanelInner {...props} />;
}
