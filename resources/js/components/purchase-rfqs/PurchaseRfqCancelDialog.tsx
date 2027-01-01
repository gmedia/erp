'use client';

import {
    FinanceField,
    FinanceFormDialog,
    FinanceFormError,
} from '@/components/finance/FinanceFormDialog';
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';
import { parseApiError } from '@/utils/errorHandling';
import { useState } from 'react';

export function PurchaseRfqCancelDialog({
    onClose,
    onSubmit,
}: Readonly<{
    onClose: () => void;
    onSubmit: (reason: string) => Promise<unknown>;
}>) {
    const { t } = useTranslation();
    const [reason, setReason] = useState('');
    const [formError, setFormError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);

    const submit = async () => {
        if (reason.trim() === '') {
            setFormError(t('purchase_rfq.ui.cancel.required'));

            return;
        }

        setSaving(true);
        setFormError(null);

        try {
            await onSubmit(reason.trim());
            onClose();
        } catch (error) {
            setFormError(parseApiError(error).message);
        } finally {
            setSaving(false);
        }
    };

    return (
        <FinanceFormDialog
            title={t('purchase_rfq.ui.cancel.title')}
            description={t('purchase_rfq.ui.cancel.description')}
            isSaving={saving}
            submitLabel={
                saving
                    ? t('purchase_rfq.ui.cancel.confirming')
                    : t('purchase_rfq.ui.cancel.confirm')
            }
            onClose={onClose}
            onSubmit={() => void submit()}
            size="md"
        >
            <FinanceFormError message={formError} />
            <FinanceField
                label={t('purchase_rfq.ui.cancel.reason')}
                htmlFor="rfq-cancel-reason"
            >
                <Textarea
                    id="rfq-cancel-reason"
                    value={reason}
                    onChange={(event) => {
                        setReason(event.target.value);
                        setFormError(null);
                    }}
                />
            </FinanceField>
        </FinanceFormDialog>
    );
}
