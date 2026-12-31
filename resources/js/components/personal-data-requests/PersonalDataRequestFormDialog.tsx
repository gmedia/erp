'use client';

import { AsyncSelect } from '@/components/common/AsyncSelect';
import {
    FinanceField,
    FinanceFormDialog,
    FinanceFormError,
    FinanceTextareaField,
} from '@/components/finance/FinanceFormDialog';
import { Input } from '@/components/ui/input';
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
import { DATE_TIME_INPUT_FORMAT } from './PersonalDataRequestStepDialog';
import {
    PERSONAL_DATA_ENDPOINT,
    REQUEST_TYPES,
    REQUESTER_RELATIONS,
    SUBJECT_TYPES,
} from './types';

interface SubjectOption {
    id: number;
    name: string;
    email: string | null;
}

interface FormValues {
    type: string;
    subject_type: string;
    subject_id: string;
    requester_relation: string;
    requester_name: string;
    requester_contact: string;
    received_at: string;
    description: string;
}

function OptionSelect({
    id,
    value,
    options,
    labelPrefix,
    onChange,
}: Readonly<{
    id: string;
    value: string;
    options: readonly string[];
    labelPrefix: string;
    onChange: (value: string) => void;
}>) {
    const { t } = useTranslation();

    return (
        <Select value={value} onValueChange={onChange}>
            <SelectTrigger id={id} className="w-full">
                <SelectValue />
            </SelectTrigger>
            <SelectContent>
                {options.map((option) => (
                    <SelectItem key={option} value={option}>
                        {t(`${labelPrefix}.${option}`)}
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );
}

export function PersonalDataRequestFormDialog({
    isSaving,
    onClose,
    onSubmit,
}: Readonly<{
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (payload: Record<string, unknown>) => Promise<unknown>;
}>) {
    const { t } = useTranslation();
    const [values, setValues] = useState<FormValues>(() => ({
        type: 'access',
        subject_type: 'customer',
        subject_id: '',
        requester_relation: 'self',
        requester_name: '',
        requester_contact: '',
        received_at: format(new Date(), DATE_TIME_INPUT_FORMAT),
        description: '',
    }));
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [formError, setFormError] = useState<string | null>(null);

    const change = (changes: Partial<FormValues>) => {
        setValues((previous) => ({ ...previous, ...changes }));
        setErrors((previous) =>
            Object.fromEntries(
                Object.entries(previous).filter(([key]) => !(key in changes)),
            ),
        );
    };

    const submit = async () => {
        const required: (keyof FormValues)[] = [
            'subject_id',
            'requester_name',
            'requester_contact',
            'received_at',
            ...(values.type === 'correction' ? ['description' as const] : []),
        ];
        const missing = required.filter((key) => values[key].trim() === '');

        if (missing.length > 0) {
            setErrors(
                Object.fromEntries(
                    missing.map((key) => [
                        key,
                        t('personal_data.form.required'),
                    ]),
                ),
            );

            return;
        }

        setFormError(null);

        try {
            await onSubmit({
                ...values,
                subject_id: Number(values.subject_id),
                received_at: new Date(values.received_at).toISOString(),
                description: values.description.trim() || null,
            });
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
            title={t('personal_data.form.title')}
            description={t('personal_data.form.description')}
            submitLabel={t('personal_data.form.submit')}
            isSaving={isSaving}
            onClose={onClose}
            onSubmit={() => void submit()}
        >
            <div className="grid gap-4 sm:grid-cols-2">
                <FinanceField
                    label={t('personal_data.form.type')}
                    htmlFor="personal-data-type"
                    error={errors.type}
                >
                    <OptionSelect
                        id="personal-data-type"
                        value={values.type}
                        options={REQUEST_TYPES}
                        labelPrefix="personal_data.type"
                        onChange={(type) => change({ type })}
                    />
                </FinanceField>
                <FinanceField
                    label={t('personal_data.form.received_at')}
                    htmlFor="personal-data-received-at"
                    error={errors.received_at}
                >
                    <Input
                        id="personal-data-received-at"
                        type="datetime-local"
                        value={values.received_at}
                        max={format(new Date(), DATE_TIME_INPUT_FORMAT)}
                        onChange={(event) =>
                            change({ received_at: event.target.value })
                        }
                    />
                </FinanceField>
                <FinanceField
                    label={t('personal_data.form.subject_type')}
                    htmlFor="personal-data-subject-type"
                    error={errors.subject_type}
                >
                    <OptionSelect
                        id="personal-data-subject-type"
                        value={values.subject_type}
                        options={SUBJECT_TYPES}
                        labelPrefix="personal_data.subject"
                        onChange={(subjectType) =>
                            change({
                                subject_type: subjectType,
                                subject_id: '',
                            })
                        }
                    />
                </FinanceField>
                <FinanceField
                    label={t('personal_data.form.subject')}
                    error={errors.subject_id}
                >
                    <AsyncSelect<SubjectOption>
                        key={values.subject_type}
                        value={values.subject_id}
                        onValueChange={(subjectId) =>
                            change({ subject_id: subjectId })
                        }
                        url={`${PERSONAL_DATA_ENDPOINT}/subjects?subject_type=${values.subject_type}`}
                        labelFn={(subject) =>
                            subject.email
                                ? `${subject.name} (${subject.email})`
                                : subject.name
                        }
                        placeholder={t(
                            'personal_data.form.subject_placeholder',
                        )}
                        label={t('personal_data.form.subject')}
                    />
                </FinanceField>
                <FinanceField
                    label={t('personal_data.form.requester_relation')}
                    htmlFor="personal-data-relation"
                    error={errors.requester_relation}
                >
                    <OptionSelect
                        id="personal-data-relation"
                        value={values.requester_relation}
                        options={REQUESTER_RELATIONS}
                        labelPrefix="personal_data.relation"
                        onChange={(relation) =>
                            change({ requester_relation: relation })
                        }
                    />
                </FinanceField>
                <FinanceField
                    label={t('personal_data.form.requester_name')}
                    htmlFor="personal-data-requester-name"
                    error={errors.requester_name}
                >
                    <Input
                        id="personal-data-requester-name"
                        value={values.requester_name}
                        maxLength={150}
                        onChange={(event) =>
                            change({ requester_name: event.target.value })
                        }
                    />
                </FinanceField>
                <FinanceField
                    className="sm:col-span-2"
                    label={t('personal_data.form.requester_contact')}
                    htmlFor="personal-data-requester-contact"
                    hint={t('personal_data.form.requester_contact_hint')}
                    error={errors.requester_contact}
                >
                    <Input
                        id="personal-data-requester-contact"
                        value={values.requester_contact}
                        maxLength={191}
                        onChange={(event) =>
                            change({ requester_contact: event.target.value })
                        }
                    />
                </FinanceField>
            </div>
            <FinanceTextareaField
                id="personal-data-description"
                label={t('personal_data.form.request_text')}
                value={values.description}
                onChange={(description) => change({ description })}
                placeholder={t('personal_data.form.request_text_placeholder')}
                error={errors.description}
            />
            <FinanceFormError message={formError} />
        </FinanceFormDialog>
    );
}
