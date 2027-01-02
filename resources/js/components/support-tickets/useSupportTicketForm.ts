'use client';

import { useTranslation } from '@/contexts/i18n-context';
import { mapFirstValidationErrors, parseApiError } from '@/utils/errorHandling';
import { useState } from 'react';

interface UseSupportTicketFormOptions<TState extends object> {
    initialValues: TState | (() => TState);
    buildPayload: (values: TState) => Record<string, unknown>;
    onSubmit: (payload: Record<string, unknown>) => Promise<unknown>;
    onClose: () => void;
}

/**
 * State form bersama dialog Support Ticket: nilai field, pembersihan error
 * per field, dan pemetaan error API saat submit.
 */
export function useSupportTicketForm<TState extends object>({
    initialValues,
    buildPayload,
    onSubmit,
    onClose,
}: Readonly<UseSupportTicketFormOptions<TState>>) {
    const { t } = useTranslation();
    const [values, setValues] = useState<TState>(initialValues);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [formError, setFormError] = useState<string | null>(null);

    const setField = <K extends keyof TState>(key: K, value: TState[K]) => {
        setValues((prev) => ({ ...prev, [key]: value }));
        const errorKey = String(key);
        setErrors((prev) => {
            if (!prev[errorKey]) return prev;
            const next = { ...prev };
            delete next[errorKey];
            return next;
        });
    };

    const handleSubmit = async () => {
        setFormError(null);
        setErrors({});

        try {
            await onSubmit(buildPayload(values));
            onClose();
        } catch (error) {
            const parsed = parseApiError(error);
            setErrors(mapFirstValidationErrors(error));
            setFormError(parsed.message || t('support_tickets.toast.failed'));
        }
    };

    const noneOption = {
        value: '',
        label: t('support_tickets.form.none_option'),
    };

    return { values, setField, errors, formError, handleSubmit, noneOption };
}
