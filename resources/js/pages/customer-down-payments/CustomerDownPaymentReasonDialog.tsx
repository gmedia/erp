'use client';

import {
    FinanceFormDialog,
    FinanceTextareaField,
} from '@/components/finance/FinanceFormDialog';
import { useTranslation } from '@/contexts/i18n-context';
import { useState } from 'react';
import { applyFormApiError } from './customer-down-payments-errors';

interface CustomerDownPaymentReasonDialogProps {
    mode: 'void' | 'reverse';
    documentNumber: string;
    invoiceNumber?: string | null;
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (payload: Record<string, string>) => Promise<void>;
}

export function CustomerDownPaymentReasonDialog({
    mode,
    documentNumber,
    invoiceNumber,
    isSaving,
    onClose,
    onSubmit,
}: Readonly<CustomerDownPaymentReasonDialogProps>) {
    const { t } = useTranslation();
    const fieldName = mode === 'void' ? 'void_reason' : 'reason';
    const [reason, setReason] = useState('');
    const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
    const prefix = `page.customer_down_payments.${mode}`;

    const submitPayload = async (payload: Record<string, string>) => {
        try {
            await onSubmit(payload);
            onClose();
        } catch (error) {
            applyFormApiError(
                error,
                t('page.customer_down_payments.toast.action_failed'),
                [fieldName],
                setFieldErrors,
            );
        }
    };

    const handleSubmit = () => {
        if (reason.trim() === '') {
            setFieldErrors({
                [fieldName]: t(`${prefix}.reason_required`),
            });

            return;
        }

        setFieldErrors({});
        void submitPayload({ [fieldName]: reason.trim() });
    };

    const description =
        mode === 'reverse' && invoiceNumber
            ? t(`${prefix}.description_with_invoice`, {
                  number: documentNumber,
                  invoice: invoiceNumber,
              })
            : t(`${prefix}.description`, { number: documentNumber });

    return (
        <FinanceFormDialog
            title={t(`${prefix}.title`)}
            description={description}
            isSaving={isSaving}
            onClose={onClose}
            onSubmit={handleSubmit}
            size="md"
            submitLabel={t(`${prefix}.submit`)}
        >
            <FinanceTextareaField
                label={t(`${prefix}.reason`)}
                id={`cdp-${mode}-reason`}
                value={reason}
                onChange={(value) => {
                    setReason(value);
                    if (fieldName in fieldErrors) {
                        setFieldErrors((previous) => {
                            const next = { ...previous };
                            delete next[fieldName];

                            return next;
                        });
                    }
                }}
                placeholder={t(`${prefix}.reason_placeholder`)}
                error={fieldErrors[fieldName]}
            />
        </FinanceFormDialog>
    );
}
