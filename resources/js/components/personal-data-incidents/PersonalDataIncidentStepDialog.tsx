'use client';

import {
    FinanceField,
    FinanceFormDialog,
    FinanceFormError,
    FinanceTextareaField,
} from '@/components/finance/FinanceFormDialog';
import { Input } from '@/components/ui/input';
import { useTranslation } from '@/contexts/i18n-context';
import { mapFirstValidationErrors, parseApiError } from '@/utils/errorHandling';
import { format } from 'date-fns';
import { useState } from 'react';
import type { IncidentStepAction, PersonalDataIncident } from './types';

export const INCIDENT_DATETIME_FORMAT = "yyyy-MM-dd'T'HH:mm";

function toLocalInputValue(iso: string | null): string {
    return iso ? format(new Date(iso), INCIDENT_DATETIME_FORMAT) : '';
}

interface PersonalDataIncidentStepDialogProps {
    action: IncidentStepAction;
    incident: PersonalDataIncident;
    isSaving: boolean;
    onClose: () => void;
    onSubmit: (payload: Record<string, unknown>) => Promise<unknown>;
}

export function PersonalDataIncidentStepDialog({
    action,
    incident,
    isSaving,
    onClose,
    onSubmit,
}: Readonly<PersonalDataIncidentStepDialogProps>) {
    const { t } = useTranslation();
    const [containmentActions, setContainmentActions] = useState(
        incident.containment_actions ?? '',
    );
    const [authorityAt, setAuthorityAt] = useState(() =>
        toLocalInputValue(incident.authority_notified_at),
    );
    const [subjectsAt, setSubjectsAt] = useState(() =>
        toLocalInputValue(incident.subjects_notified_at),
    );
    const [notificationReference, setNotificationReference] = useState(
        incident.notification_reference ?? '',
    );
    const [closureNotes, setClosureNotes] = useState('');
    const [error, setError] = useState<string | null>(null);

    const dialogMeta: Record<
        IncidentStepAction,
        { titleKey: string; descriptionKey: string; submitKey: string }
    > = {
        assess: {
            titleKey: 'personal_data_incident.assess.title',
            descriptionKey: 'personal_data_incident.assess.description',
            submitKey: 'personal_data_incident.action.assess',
        },
        notify: {
            titleKey: 'personal_data_incident.notify.title',
            descriptionKey: 'personal_data_incident.notify.description',
            submitKey: 'personal_data_incident.action.notify',
        },
        'request-close': {
            titleKey: 'personal_data_incident.request_close.title',
            descriptionKey: 'personal_data_incident.request_close.description',
            submitKey: 'personal_data_incident.action.request_close',
        },
    };

    const meta = dialogMeta[action];
    const canSubmit =
        (action !== 'notify' || authorityAt !== '' || subjectsAt !== '') &&
        (action !== 'request-close' || closureNotes.trim() !== '');

    const submit = async () => {
        const payload: Record<string, unknown> = {};

        if (action === 'assess') {
            payload.containment_actions = containmentActions.trim() || null;
        } else if (action === 'notify') {
            payload.authority_notified_at = authorityAt
                ? new Date(authorityAt).toISOString()
                : null;
            payload.subjects_notified_at = subjectsAt
                ? new Date(subjectsAt).toISOString()
                : null;
            payload.notification_reference =
                notificationReference.trim() || null;
            payload.containment_actions = containmentActions.trim() || null;
        } else {
            payload.closure_notes = closureNotes.trim();
        }

        setError(null);

        try {
            await onSubmit(payload);
            onClose();
        } catch (caught) {
            const [firstError] = Object.values(
                mapFirstValidationErrors(caught),
            );
            setError(firstError ?? parseApiError(caught).message);
        }
    };

    return (
        <FinanceFormDialog
            title={t(meta.titleKey)}
            description={t(meta.descriptionKey)}
            submitLabel={t(meta.submitKey)}
            isSaving={isSaving}
            canSubmit={canSubmit}
            size="md"
            onClose={onClose}
            onSubmit={() => void submit()}
        >
            {action === 'notify' ? (
                <div className="grid gap-4 sm:grid-cols-2">
                    <FinanceField
                        label={t('personal_data_incident.notify.authority_at')}
                        htmlFor="incident-authority-notified-at"
                    >
                        <Input
                            id="incident-authority-notified-at"
                            type="datetime-local"
                            value={authorityAt}
                            max={format(new Date(), INCIDENT_DATETIME_FORMAT)}
                            onChange={(event) =>
                                setAuthorityAt(event.target.value)
                            }
                        />
                    </FinanceField>
                    <FinanceField
                        label={t('personal_data_incident.notify.subjects_at')}
                        htmlFor="incident-subjects-notified-at"
                    >
                        <Input
                            id="incident-subjects-notified-at"
                            type="datetime-local"
                            value={subjectsAt}
                            max={format(new Date(), INCIDENT_DATETIME_FORMAT)}
                            onChange={(event) =>
                                setSubjectsAt(event.target.value)
                            }
                        />
                    </FinanceField>
                    <FinanceField
                        className="sm:col-span-2"
                        label={t('personal_data_incident.notify.reference')}
                        htmlFor="incident-notification-reference"
                    >
                        <Input
                            id="incident-notification-reference"
                            value={notificationReference}
                            maxLength={191}
                            placeholder={t(
                                'personal_data_incident.notify.reference_placeholder',
                            )}
                            onChange={(event) =>
                                setNotificationReference(event.target.value)
                            }
                        />
                    </FinanceField>
                </div>
            ) : null}

            {action === 'assess' || action === 'notify' ? (
                <FinanceTextareaField
                    id="incident-step-containment"
                    label={t('personal_data_incident.form.containment_actions')}
                    value={containmentActions}
                    onChange={setContainmentActions}
                    placeholder={t(
                        'personal_data_incident.form.containment_placeholder',
                    )}
                />
            ) : null}

            {action === 'request-close' ? (
                <FinanceTextareaField
                    id="incident-closure-notes"
                    label={t('personal_data_incident.request_close.notes')}
                    value={closureNotes}
                    onChange={setClosureNotes}
                    placeholder={t(
                        'personal_data_incident.request_close.placeholder',
                    )}
                />
            ) : null}

            <FinanceFormError message={error} />
        </FinanceFormDialog>
    );
}
