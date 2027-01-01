'use client';

import { PageBanner } from '@/components/common/PageBanner';
import { StatusActionDialog } from '@/components/common/StatusActionDialog';
import { ViewField } from '@/components/common/ViewField';
import { ViewModalShell } from '@/components/common/ViewModalShell';
import {
    FinanceDetailState,
    useFinanceDetail,
} from '@/components/finance/FinanceDetail';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useAuth } from '@/contexts/auth-context';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import { formatDateTime } from '@/utils/formatters';
import { memo, useState } from 'react';
import {
    IncidentDeadlineCell,
    IncidentSeverityBadge,
    IncidentStatusBadge,
} from './PersonalDataIncidentColumns';
import { PersonalDataIncidentFormDialog } from './PersonalDataIncidentFormDialog';
import { PersonalDataIncidentStepDialog } from './PersonalDataIncidentStepDialog';
import {
    isIncidentOpen,
    PERSONAL_DATA_INCIDENTS_ENDPOINT,
    PERSONAL_DATA_INCIDENTS_QUERY_KEY,
    type IncidentStepAction,
    type PersonalDataIncident,
} from './types';
import { usePersonalDataIncidentMutations } from './usePersonalDataIncidents';

function IncidentFields({
    incident,
}: Readonly<{ incident: PersonalDataIncident }>) {
    const { t } = useTranslation();
    const notRecorded = t('personal_data_incident.detail.not_recorded');

    return (
        <div className="space-y-4">
            <div className="grid gap-3 sm:grid-cols-2">
                <ViewField
                    label={t('personal_data_incident.list.status')}
                    value={<IncidentStatusBadge incident={incident} />}
                />
                <ViewField
                    label={t('personal_data_incident.list.severity')}
                    value={
                        <IncidentSeverityBadge severity={incident.severity} />
                    }
                />
                <ViewField
                    label={t('personal_data_incident.form.title')}
                    value={incident.title}
                />
                <ViewField
                    label={t('personal_data_incident.detail.branch')}
                    value={
                        incident.branch?.name ??
                        t('personal_data_incident.branch_all')
                    }
                />
                <ViewField
                    label={t('personal_data_incident.detail.detected_at')}
                    value={formatDateTime(incident.detected_at)}
                />
                <ViewField
                    label={t('personal_data_incident.detail.deadline_at')}
                    value={<IncidentDeadlineCell incident={incident} />}
                />
                <ViewField
                    label={t('personal_data_incident.detail.estimated_count')}
                    value={
                        incident.estimated_affected_count === null
                            ? notRecorded
                            : String(incident.estimated_affected_count)
                    }
                />
                <ViewField
                    label={t('personal_data_incident.detail.reported_by')}
                    value={incident.reported_by?.name ?? notRecorded}
                />
                <ViewField
                    label={t(
                        'personal_data_incident.detail.authority_notified_at',
                    )}
                    value={
                        incident.authority_notified_at
                            ? formatDateTime(incident.authority_notified_at)
                            : notRecorded
                    }
                />
                <ViewField
                    label={t(
                        'personal_data_incident.detail.subjects_notified_at',
                    )}
                    value={
                        incident.subjects_notified_at
                            ? formatDateTime(incident.subjects_notified_at)
                            : notRecorded
                    }
                />
                <ViewField
                    label={t(
                        'personal_data_incident.detail.notification_reference',
                    )}
                    value={incident.notification_reference ?? notRecorded}
                />
                <ViewField
                    label={t('personal_data_incident.detail.closed_by')}
                    value={incident.closed_by?.name ?? notRecorded}
                />
                <ViewField
                    label={t('personal_data_incident.detail.close_approved_by')}
                    value={incident.close_approved_by?.name ?? notRecorded}
                />
                <ViewField
                    label={t('personal_data_incident.detail.closed_at')}
                    value={
                        incident.closed_at
                            ? formatDateTime(incident.closed_at)
                            : notRecorded
                    }
                />
            </div>

            <ViewField
                label={t('personal_data_incident.detail.categories')}
                value={
                    <div className="flex flex-wrap gap-1">
                        {incident.affected_data_categories.map((category) => (
                            <Badge key={category} variant="neutral">
                                {t(
                                    `personal_data_incident.category.${category}`,
                                )}
                            </Badge>
                        ))}
                    </div>
                }
            />

            <ViewField
                label={t('personal_data_incident.detail.summary')}
                value={incident.summary}
            />
            <ViewField
                label={t('personal_data_incident.detail.containment_actions')}
                value={incident.containment_actions ?? notRecorded}
            />
            {incident.closure_notes ? (
                <ViewField
                    label={t('personal_data_incident.detail.closure_notes')}
                    value={incident.closure_notes}
                />
            ) : null}
        </div>
    );
}

export const PersonalDataIncidentDetailDialog = memo(
    function PersonalDataIncidentDetailDialog({
        ulid,
        onClose,
    }: Readonly<{ ulid: string; onClose: () => void }>) {
        const { t } = useTranslation();
        const { can } = usePermissions();
        const { user } = useAuth();
        const query = useFinanceDetail<PersonalDataIncident>(
            PERSONAL_DATA_INCIDENTS_ENDPOINT,
            PERSONAL_DATA_INCIDENTS_QUERY_KEY,
            ulid,
        );
        const incident = query.data;
        const { update, remove, step, approveClose, downloadPdf } =
            usePersonalDataIncidentMutations();
        const [stepAction, setStepAction] = useState<IncidentStepAction | null>(
            null,
        );
        const [editing, setEditing] = useState(false);
        const [confirmClose, setConfirmClose] = useState(false);
        const [confirmDelete, setConfirmDelete] = useState(false);

        const canCreate = can('personal_data_incident.create');
        const canApproveClose = can('personal_data_incident.approve_close');
        const initiatedByMe =
            user !== null && incident?.closed_by?.id === user.id;

        const footer = (item: PersonalDataIncident) => {
            const buttons = [];

            if (canCreate) {
                if (item.status === 'detected') {
                    buttons.push(
                        <Button
                            key="delete"
                            type="button"
                            variant="destructive-soft"
                            onClick={() => setConfirmDelete(true)}
                        >
                            {t('personal_data_incident.action.delete')}
                        </Button>,
                    );
                }

                if (isIncidentOpen(item) && !item.close_pending) {
                    buttons.push(
                        <Button
                            key="edit"
                            type="button"
                            variant="outline"
                            onClick={() => setEditing(true)}
                        >
                            {t('personal_data_incident.action.edit')}
                        </Button>,
                    );
                }

                if (item.status === 'detected') {
                    buttons.push(
                        <Button
                            key="assess"
                            type="button"
                            onClick={() => setStepAction('assess')}
                        >
                            {t('personal_data_incident.action.assess')}
                        </Button>,
                    );
                }

                if (
                    (item.status === 'assessing' ||
                        item.status === 'notified') &&
                    !item.close_pending
                ) {
                    buttons.push(
                        <Button
                            key="notify"
                            type="button"
                            variant={
                                item.status === 'assessing'
                                    ? 'default'
                                    : 'outline'
                            }
                            onClick={() => setStepAction('notify')}
                        >
                            {t('personal_data_incident.action.notify')}
                        </Button>,
                    );
                }

                if (item.status === 'notified' && !item.close_pending) {
                    buttons.push(
                        <Button
                            key="request-close"
                            type="button"
                            onClick={() => setStepAction('request-close')}
                        >
                            {t('personal_data_incident.action.request_close')}
                        </Button>,
                    );
                }
            }

            if (canApproveClose && item.close_pending && !initiatedByMe) {
                buttons.push(
                    <Button
                        key="approve-close"
                        type="button"
                        onClick={() => setConfirmClose(true)}
                    >
                        {t('personal_data_incident.action.approve_close')}
                    </Button>,
                );
            }

            buttons.push(
                <Button
                    key="pdf"
                    type="button"
                    variant="secondary"
                    disabled={downloadPdf.isPending}
                    onClick={() => downloadPdf.mutate(item)}
                >
                    {t('personal_data_incident.action.pdf')}
                </Button>,
            );

            return buttons;
        };

        return (
            <>
                <ViewModalShell
                    open
                    onClose={onClose}
                    title={
                        incident?.incident_number ??
                        t('personal_data_incident.title')
                    }
                    description={t('personal_data_incident.detail.description')}
                    contentClassName="sm:max-w-3xl"
                    footer={incident ? footer(incident) : undefined}
                >
                    <FinanceDetailState
                        query={query}
                        errorMessage={t('personal_data_incident.load_error')}
                    >
                        {(item) => (
                            <div className="space-y-4">
                                <PageBanner
                                    tone="info"
                                    title={t(
                                        'personal_data_incident.detail.no_pii_warning',
                                    )}
                                />
                                {item.close_pending ? (
                                    <PageBanner
                                        tone="warning"
                                        title={t(
                                            initiatedByMe
                                                ? 'personal_data_incident.close.second_person_banner'
                                                : 'personal_data_incident.close.pending_banner',
                                            {
                                                name:
                                                    item.closed_by?.name ??
                                                    t(
                                                        'personal_data_incident.detail.not_recorded',
                                                    ),
                                            },
                                        )}
                                    />
                                ) : null}
                                <IncidentFields incident={item} />
                            </div>
                        )}
                    </FinanceDetailState>
                </ViewModalShell>

                {editing && incident ? (
                    <PersonalDataIncidentFormDialog
                        incident={incident}
                        isSaving={update.isPending}
                        onClose={() => setEditing(false)}
                        onSubmit={(payload) =>
                            update.mutateAsync({ ulid, payload })
                        }
                    />
                ) : null}

                {stepAction && incident ? (
                    <PersonalDataIncidentStepDialog
                        key={stepAction}
                        action={stepAction}
                        incident={incident}
                        isSaving={step.isPending}
                        onClose={() => setStepAction(null)}
                        onSubmit={(payload) =>
                            step.mutateAsync({
                                ulid,
                                action: stepAction,
                                payload,
                            })
                        }
                    />
                ) : null}

                <StatusActionDialog
                    config={
                        confirmClose
                            ? {
                                  action: 'approve-close',
                                  label: t(
                                      'personal_data_incident.action.approve_close',
                                  ),
                                  title: t(
                                      'personal_data_incident.close.confirm_title',
                                  ),
                                  description: t(
                                      'personal_data_incident.close.confirm_description',
                                  ),
                                  confirmLabel: t(
                                      'personal_data_incident.action.approve_close',
                                  ),
                              }
                            : undefined
                    }
                    processing={approveClose.isPending}
                    processingLabel={t('common.saving')}
                    onConfirm={() =>
                        approveClose.mutate(ulid, {
                            onSettled: () => setConfirmClose(false),
                        })
                    }
                    onCancel={() => setConfirmClose(false)}
                />

                <StatusActionDialog
                    config={
                        confirmDelete
                            ? {
                                  action: 'delete',
                                  label: t(
                                      'personal_data_incident.action.delete',
                                  ),
                                  title: t(
                                      'personal_data_incident.delete.title',
                                  ),
                                  description: t(
                                      'personal_data_incident.delete.description',
                                  ),
                                  confirmLabel: t(
                                      'personal_data_incident.action.delete',
                                  ),
                              }
                            : undefined
                    }
                    processing={remove.isPending}
                    processingLabel={t('common.saving')}
                    onConfirm={() =>
                        remove.mutate(ulid, {
                            onSuccess: onClose,
                            onSettled: () => setConfirmDelete(false),
                        })
                    }
                    onCancel={() => setConfirmDelete(false)}
                />
            </>
        );
    },
);
