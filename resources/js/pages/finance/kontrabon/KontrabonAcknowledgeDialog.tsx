'use client';

import { FilterDatePicker } from '@/components/common/FilterDatePicker';
import {
    FinanceField,
    FinanceFormDialog,
} from '@/components/finance/FinanceFormDialog';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';
import { toDateInputValue } from '@/utils/date-format';
import { useState } from 'react';
import type { Kontrabon } from './kontrabon-helpers';

function defaultDueDate(agreedDueDate: string | null): string {
    if (agreedDueDate) {
        return agreedDueDate;
    }

    const date = new Date();
    date.setDate(date.getDate() + 30);

    return toDateInputValue(date);
}

export function KontrabonAcknowledgeDialog({
    kontrabon,
    isSaving,
    onClose,
    onSubmit,
}: Readonly<{
    kontrabon: Kontrabon;
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (payload: Record<string, unknown>) => void;
}>) {
    const { t } = useTranslation();
    const [receiptDate, setReceiptDate] = useState(
        toDateInputValue(new Date()),
    );
    const [agreedDueDate, setAgreedDueDate] = useState(() =>
        defaultDueDate(kontrabon.agreed_due_date),
    );
    const [recipientName, setRecipientName] = useState(
        kontrabon.recipient_name ?? '',
    );
    const [referenceNumber, setReferenceNumber] = useState(
        kontrabon.reference_number ?? '',
    );
    const [notes, setNotes] = useState(kontrabon.notes ?? '');
    const [error, setError] = useState<string | null>(null);

    const handleSubmit = () => {
        if (
            receiptDate === '' ||
            agreedDueDate === '' ||
            recipientName.trim() === ''
        ) {
            setError(t('page.kontrabon.ack.required'));

            return;
        }

        setError(null);
        onSubmit({
            receipt_date: receiptDate,
            agreed_due_date: agreedDueDate,
            recipient_name: recipientName.trim(),
            reference_number:
                referenceNumber.trim() === '' ? null : referenceNumber.trim(),
            notes: notes.trim() === '' ? null : notes,
        });
    };

    return (
        <FinanceFormDialog
            title={t('page.kontrabon.ack.title')}
            description={t('page.kontrabon.ack.description')}
            isSaving={isSaving}
            onClose={onClose}
            onSubmit={handleSubmit}
            size="md"
            submitLabel={t('page.kontrabon.ack.submit')}
        >
            <div className="grid gap-4 sm:grid-cols-2">
                <FinanceField
                    label={t('page.kontrabon.ack.receipt_date')}
                    htmlFor="kontrabon-ack-receipt-date"
                >
                    <FilterDatePicker
                        id="kontrabon-ack-receipt-date"
                        value={receiptDate}
                        onChange={(event) => setReceiptDate(event.target.value)}
                    />
                </FinanceField>
                <FinanceField
                    label={t('page.kontrabon.ack.agreed_due_date')}
                    htmlFor="kontrabon-ack-agreed-date"
                >
                    <FilterDatePicker
                        id="kontrabon-ack-agreed-date"
                        value={agreedDueDate}
                        onChange={(event) =>
                            setAgreedDueDate(event.target.value)
                        }
                    />
                </FinanceField>
                <FinanceField
                    label={t('page.kontrabon.ack.recipient_name')}
                    htmlFor="kontrabon-ack-recipient"
                >
                    <Input
                        id="kontrabon-ack-recipient"
                        value={recipientName}
                        onChange={(event) =>
                            setRecipientName(event.target.value)
                        }
                        placeholder={t(
                            'page.kontrabon.ack.recipient_name_placeholder',
                        )}
                    />
                </FinanceField>
                <FinanceField
                    label={t('page.kontrabon.ack.reference_number')}
                    htmlFor="kontrabon-ack-reference"
                >
                    <Input
                        id="kontrabon-ack-reference"
                        value={referenceNumber}
                        onChange={(event) =>
                            setReferenceNumber(event.target.value)
                        }
                        placeholder={t(
                            'page.kontrabon.ack.reference_number_placeholder',
                        )}
                    />
                </FinanceField>
            </div>

            <FinanceField
                label={t('page.kontrabon.ack.notes')}
                htmlFor="kontrabon-ack-notes"
            >
                <Textarea
                    id="kontrabon-ack-notes"
                    value={notes}
                    onChange={(event) => setNotes(event.target.value)}
                    placeholder={t('page.kontrabon.ack.notes_placeholder')}
                />
            </FinanceField>

            {error ? (
                <p role="alert" className="text-sm text-destructive">
                    {error}
                </p>
            ) : null}
        </FinanceFormDialog>
    );
}
