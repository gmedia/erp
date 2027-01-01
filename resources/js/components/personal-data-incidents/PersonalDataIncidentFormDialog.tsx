'use client';

import {
    FinanceField,
    FinanceFormDialog,
    FinanceFormError,
    FinanceTextareaField,
} from '@/components/finance/FinanceFormDialog';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslation } from '@/contexts/i18n-context';
import { mapFirstValidationErrors, parseApiError } from '@/utils/errorHandling';
import { format } from 'date-fns';
import { useState } from 'react';
import { INCIDENT_DATETIME_FORMAT } from './PersonalDataIncidentStepDialog';
import {
    INCIDENT_DATA_CATEGORIES,
    INCIDENT_SEVERITIES,
    type IncidentDataCategory,
    type PersonalDataIncident,
} from './types';

interface FormValues {
    title: string;
    severity: string;
    detected_at: string;
    affected_data_categories: IncidentDataCategory[];
    estimated_affected_count: string;
    summary: string;
    containment_actions: string;
}

export function PersonalDataIncidentFormDialog({
    incident,
    isSaving,
    onClose,
    onSubmit,
}: Readonly<{
    incident?: PersonalDataIncident;
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (payload: Record<string, unknown>) => Promise<unknown>;
}>) {
    const { t } = useTranslation();
    const isEditing = incident !== undefined;
    const [values, setValues] = useState<FormValues>(() => ({
        title: incident?.title ?? '',
        severity: incident?.severity ?? 'medium',
        detected_at: incident
            ? format(new Date(incident.detected_at), INCIDENT_DATETIME_FORMAT)
            : format(new Date(), INCIDENT_DATETIME_FORMAT),
        affected_data_categories: incident
            ? [...incident.affected_data_categories]
            : ['contact'],
        estimated_affected_count:
            incident?.estimated_affected_count === null ||
            incident?.estimated_affected_count === undefined
                ? ''
                : String(incident.estimated_affected_count),
        summary: incident?.summary ?? '',
        containment_actions: incident?.containment_actions ?? '',
    }));
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [formError, setFormError] = useState<string | null>(null);

    const change = <K extends keyof FormValues>(
        key: K,
        value: FormValues[K],
    ) => {
        setValues((prev) => ({ ...prev, [key]: value }));
        setErrors((prev) => {
            if (!(key in prev)) {
                return prev;
            }
            const next = { ...prev };
            delete next[key];
            return next;
        });
    };

    const toggleCategory = (
        category: IncidentDataCategory,
        checked: boolean,
    ) => {
        const next = checked
            ? Array.from(
                  new Set([...values.affected_data_categories, category]),
              )
            : values.affected_data_categories.filter(
                  (item) => item !== category,
              );
        change('affected_data_categories', next);
    };

    const submit = async () => {
        const nextErrors: Record<string, string> = {};

        if (values.title.trim() === '') {
            nextErrors.title = t('personal_data_incident.form.required');
        }
        if (values.summary.trim() === '') {
            nextErrors.summary = t('personal_data_incident.form.required');
        }
        if (!isEditing && values.detected_at.trim() === '') {
            nextErrors.detected_at = t('personal_data_incident.form.required');
        }
        if (values.affected_data_categories.length === 0) {
            nextErrors.affected_data_categories = t(
                'personal_data_incident.form.categories_required',
            );
        }

        if (Object.keys(nextErrors).length > 0) {
            setErrors(nextErrors);
            return;
        }

        const payload: Record<string, unknown> = {
            title: values.title.trim(),
            severity: values.severity,
            affected_data_categories: values.affected_data_categories,
            estimated_affected_count:
                values.estimated_affected_count.trim() === ''
                    ? null
                    : Number(values.estimated_affected_count),
            summary: values.summary.trim(),
            containment_actions: values.containment_actions.trim() || null,
        };

        if (!isEditing) {
            payload.detected_at = new Date(values.detected_at).toISOString();
        }

        setFormError(null);

        try {
            await onSubmit(payload);
            onClose();
        } catch (error) {
            const fieldErrors = mapFirstValidationErrors(error);
            setErrors(fieldErrors);

            if (Object.keys(fieldErrors).length === 0) {
                setFormError(parseApiError(error).message);
            }
        }
    };

    return (
        <FinanceFormDialog
            title={t(
                isEditing
                    ? 'personal_data_incident.form.edit_title'
                    : 'personal_data_incident.form.create_title',
            )}
            description={t('personal_data_incident.form.description')}
            submitLabel={t(
                isEditing
                    ? 'personal_data_incident.form.edit_submit'
                    : 'personal_data_incident.form.submit',
            )}
            isSaving={isSaving}
            onClose={onClose}
            onSubmit={() => void submit()}
        >
            <div className="grid gap-4 sm:grid-cols-2">
                <FinanceField
                    className="sm:col-span-2"
                    label={t('personal_data_incident.form.title')}
                    htmlFor="incident-title"
                    hint={t('personal_data_incident.form.no_pii_hint')}
                    error={errors.title}
                >
                    <Input
                        id="incident-title"
                        value={values.title}
                        maxLength={200}
                        placeholder={t(
                            'personal_data_incident.form.title_placeholder',
                        )}
                        onChange={(event) =>
                            change('title', event.target.value)
                        }
                    />
                </FinanceField>

                <FinanceField
                    label={t('personal_data_incident.form.severity')}
                    htmlFor="incident-severity"
                    error={errors.severity}
                >
                    <Select
                        value={values.severity}
                        onValueChange={(severity) =>
                            change('severity', severity)
                        }
                    >
                        <SelectTrigger
                            id="incident-severity"
                            className="w-full"
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {INCIDENT_SEVERITIES.map((severity) => (
                                <SelectItem key={severity} value={severity}>
                                    {t(
                                        `personal_data_incident.severity.${severity}`,
                                    )}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </FinanceField>

                <FinanceField
                    label={t('personal_data_incident.form.estimated_count')}
                    htmlFor="incident-estimated-count"
                    error={errors.estimated_affected_count}
                >
                    <Input
                        id="incident-estimated-count"
                        type="number"
                        min={0}
                        step={1}
                        value={values.estimated_affected_count}
                        onChange={(event) =>
                            change(
                                'estimated_affected_count',
                                event.target.value,
                            )
                        }
                    />
                </FinanceField>

                {!isEditing ? (
                    <FinanceField
                        className="sm:col-span-2"
                        label={t('personal_data_incident.form.detected_at')}
                        htmlFor="incident-detected-at"
                        error={errors.detected_at}
                    >
                        <Input
                            id="incident-detected-at"
                            type="datetime-local"
                            value={values.detected_at}
                            max={format(new Date(), INCIDENT_DATETIME_FORMAT)}
                            onChange={(event) =>
                                change('detected_at', event.target.value)
                            }
                        />
                    </FinanceField>
                ) : null}

                <FinanceField
                    className="sm:col-span-2"
                    label={t('personal_data_incident.form.categories')}
                    error={errors.affected_data_categories}
                >
                    <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                        {INCIDENT_DATA_CATEGORIES.map((category) => {
                            const checkboxId = `incident-category-${category}`;
                            const checked =
                                values.affected_data_categories.includes(
                                    category,
                                );

                            return (
                                <div
                                    key={category}
                                    className="flex items-center gap-2"
                                >
                                    <Checkbox
                                        id={checkboxId}
                                        checked={checked}
                                        onCheckedChange={(state) =>
                                            toggleCategory(
                                                category,
                                                state === true,
                                            )
                                        }
                                    />
                                    <Label
                                        htmlFor={checkboxId}
                                        className="text-sm font-normal"
                                    >
                                        {t(
                                            `personal_data_incident.category.${category}`,
                                        )}
                                    </Label>
                                </div>
                            );
                        })}
                    </div>
                </FinanceField>
            </div>

            <FinanceTextareaField
                id="incident-summary"
                label={t('personal_data_incident.form.summary')}
                value={values.summary}
                onChange={(summary) => change('summary', summary)}
                placeholder={t(
                    'personal_data_incident.form.summary_placeholder',
                )}
                error={errors.summary}
            />

            <FinanceTextareaField
                id="incident-containment-actions"
                label={t('personal_data_incident.form.containment_actions')}
                value={values.containment_actions}
                onChange={(containment) =>
                    change('containment_actions', containment)
                }
                placeholder={t(
                    'personal_data_incident.form.containment_placeholder',
                )}
                error={errors.containment_actions}
            />

            <FinanceFormError message={formError} />
        </FinanceFormDialog>
    );
}
