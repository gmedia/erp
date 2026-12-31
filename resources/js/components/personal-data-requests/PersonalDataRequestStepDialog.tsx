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
import { useTranslation } from '@/contexts/i18n-context';
import { mapFirstValidationErrors, parseApiError } from '@/utils/errorHandling';
import { format } from 'date-fns';
import { useState } from 'react';
import type { StepAction } from './types';

const NOTE_FIELD: Partial<Record<StepAction, string>> = {
    verify: 'verification_note',
    reject: 'rejection_reason',
    complete: 'completion_note',
};

export const DATE_TIME_INPUT_FORMAT = "yyyy-MM-dd'T'HH:mm";

interface PersonalDataRequestStepDialogProps {
    action: StepAction;
    /** Jumlah dokumen yang mencetak nama subjek; hanya dipakai saat menyetujui. */
    documentsToArchive: number;
    noteRequired: boolean;
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (payload: Record<string, unknown>) => Promise<unknown>;
}

export function PersonalDataRequestStepDialog({
    action,
    documentsToArchive,
    noteRequired,
    isSaving,
    onClose,
    onSubmit,
}: Readonly<PersonalDataRequestStepDialogProps>) {
    const { t } = useTranslation();
    const [note, setNote] = useState('');
    const [notifiedAt, setNotifiedAt] = useState(() =>
        format(new Date(), DATE_TIME_INPUT_FORMAT),
    );
    const [archived, setArchived] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const noteField = NOTE_FIELD[action];
    const mustConfirmArchive = action === 'approve' && documentsToArchive > 0;

    const canSubmit =
        (!noteField || !noteRequired || note.trim() !== '') &&
        (action !== 'notify' || notifiedAt !== '') &&
        (!mustConfirmArchive || archived);

    const submit = async () => {
        const payload: Record<string, unknown> = noteField
            ? { [noteField]: note.trim() === '' ? null : note.trim() }
            : {};

        if (action === 'notify') {
            payload.notified_at = new Date(notifiedAt).toISOString();
        }

        if (action === 'approve') {
            payload.documents_archived = archived;
        }

        setError(null);

        try {
            await onSubmit(payload);
            onClose();
        } catch (caught) {
            const [fieldError] = Object.values(
                mapFirstValidationErrors(caught),
            );
            setError(fieldError ?? parseApiError(caught).message);
        }
    };

    return (
        <FinanceFormDialog
            title={t(`personal_data.${action}.title`)}
            description={t(`personal_data.${action}.description`)}
            isSaving={isSaving}
            canSubmit={canSubmit}
            submitLabel={t(`personal_data.action.${action}`)}
            onClose={onClose}
            onSubmit={() => void submit()}
            size="md"
        >
            {noteField ? (
                <FinanceTextareaField
                    id="personal-data-note"
                    label={t(`personal_data.${action}.note`)}
                    value={note}
                    onChange={setNote}
                    placeholder={t(`personal_data.${action}.placeholder`)}
                />
            ) : null}
            {action === 'notify' ? (
                <FinanceField
                    label={t('personal_data.notify.date')}
                    htmlFor="personal-data-notified-at"
                >
                    <Input
                        id="personal-data-notified-at"
                        type="datetime-local"
                        value={notifiedAt}
                        max={format(new Date(), DATE_TIME_INPUT_FORMAT)}
                        onChange={(event) => setNotifiedAt(event.target.value)}
                    />
                </FinanceField>
            ) : null}
            {mustConfirmArchive ? (
                <div className="flex items-start gap-2">
                    <Checkbox
                        id="personal-data-archived"
                        className="mt-0.5"
                        checked={archived}
                        onCheckedChange={(checked) =>
                            setArchived(checked === true)
                        }
                    />
                    <div className="space-y-1">
                        <Label htmlFor="personal-data-archived">
                            {t('personal_data.approve.archived')}
                        </Label>
                        <p className="text-xs text-muted-foreground">
                            {t('personal_data.approve.archived_hint', {
                                count: String(documentsToArchive),
                            })}
                        </p>
                    </div>
                </div>
            ) : null}
            <FinanceFormError message={error} />
        </FinanceFormDialog>
    );
}
