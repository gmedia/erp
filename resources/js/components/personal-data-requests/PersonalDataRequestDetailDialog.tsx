'use client';

import { PageBanner } from '@/components/common/PageBanner';
import { StatusActionDialog } from '@/components/common/StatusActionDialog';
import { ViewField } from '@/components/common/ViewField';
import { ViewModalShell } from '@/components/common/ViewModalShell';
import {
    FinanceDetailState,
    useFinanceDetail,
} from '@/components/finance/FinanceDetail';
import { Button } from '@/components/ui/button';
import { useAuth } from '@/contexts/auth-context';
import { useTranslation } from '@/contexts/i18n-context';
import { usePermissions } from '@/hooks/usePermissions';
import { formatDateTime } from '@/utils/formatters';
import { memo, useState } from 'react';
import { Link } from 'react-router-dom';
import { DeletionSummary } from './DeletionSummary';
import {
    DeadlineCell,
    NotificationBadge,
    RequestStatusBadge,
} from './PersonalDataRequestColumns';
import { PersonalDataRequestStepDialog } from './PersonalDataRequestStepDialog';
import {
    isOpen,
    PERSONAL_DATA_ENDPOINT,
    PERSONAL_DATA_QUERY_KEY,
    REQUEST_STEPS,
    subjectRecordPath,
    type PersonalDataRequest,
    type StepAction,
} from './types';
import {
    useDeletionPreview,
    usePersonalDataRequestMutations,
} from './usePersonalDataRequests';

function RequestFields({
    request,
}: Readonly<{ request: PersonalDataRequest }>) {
    const { t } = useTranslation();
    const requester = [request.requester_name, request.requester_contact]
        .filter(Boolean)
        .join(', ');
    const notes = [
        ['form.request_text', request.description],
        ['verify.note', request.verification_note],
        ['complete.note', request.completion_note],
        ['reject.note', request.rejection_reason],
    ] as const;

    return (
        <div className="grid gap-3 sm:grid-cols-2">
            <ViewField
                label={t('personal_data.list.status')}
                value={
                    <div className="flex flex-wrap gap-1">
                        <RequestStatusBadge status={request.status} />
                        <NotificationBadge request={request} />
                    </div>
                }
            />
            <ViewField
                label={t('personal_data.form.type')}
                value={t(`personal_data.type.${request.type}`)}
            />
            <ViewField
                label={t(`personal_data.subject.${request.subject.type}`)}
                value={request.subject.name}
            />
            <ViewField
                label={t('personal_data.detail.subject_reference')}
                value={request.subject.ulid}
            />
            <ViewField
                label={t('personal_data.list.received')}
                value={formatDateTime(request.received_at)}
            />
            <ViewField
                label={t('personal_data.list.deadline')}
                value={<DeadlineCell request={request} />}
            />
            <ViewField
                label={t('personal_data.form.requester_relation')}
                value={t(
                    `personal_data.relation.${request.requester_relation}`,
                )}
            />
            <ViewField
                label={t('personal_data.detail.requester')}
                value={requester || t('personal_data.detail.requester_removed')}
            />
            {notes.map(([key, value]) =>
                value ? (
                    <ViewField
                        key={key}
                        label={t(`personal_data.${key}`)}
                        value={value}
                    />
                ) : null,
            )}
        </div>
    );
}

function RequestSteps({ request }: Readonly<{ request: PersonalDataRequest }>) {
    const { t } = useTranslation();

    return (
        <section className="space-y-2">
            <h3 className="text-xs font-medium text-muted-foreground">
                {t('personal_data.detail.steps')}
            </h3>
            <ul className="space-y-1 text-sm">
                {REQUEST_STEPS.map((name) => {
                    const step = request.steps[name];

                    return step ? (
                        <li
                            key={name}
                            className="flex flex-wrap justify-between gap-x-4"
                        >
                            <span>{t(`personal_data.step.${name}`)}</span>
                            <span className="text-xs text-muted-foreground">
                                {formatDateTime(step.at)}
                                {step.by ? `, ${step.by.name}` : ''}
                            </span>
                        </li>
                    ) : null;
                })}
            </ul>
        </section>
    );
}

export const PersonalDataRequestDetailDialog = memo(
    function PersonalDataRequestDetailDialog({
        ulid,
        onClose,
    }: Readonly<{ ulid: string; onClose: () => void }>) {
        const { t } = useTranslation();
        const { can } = usePermissions();
        const { user } = useAuth();
        const query = useFinanceDetail<PersonalDataRequest>(
            PERSONAL_DATA_ENDPOINT,
            PERSONAL_DATA_QUERY_KEY,
            ulid,
        );
        const request = query.data;
        const preview = useDeletionPreview(request);
        const { step, execute, download } = usePersonalDataRequestMutations();
        const [action, setAction] = useState<StepAction | null>(null);
        const [confirmExecute, setConfirmExecute] = useState(false);

        const canProcess = can('personal_data_request.process');
        const canApprove = can('personal_data_request.approve_deletion');
        const previewActive =
            request !== undefined &&
            request.type === 'deletion' &&
            isOpen(request);
        const holds = previewActive ? (preview.data?.holds ?? []) : [];
        const recordPath =
            request?.type === 'correction' ? subjectRecordPath(request) : null;
        const handledByMe =
            user !== null &&
            [request?.steps.registered, request?.steps.verified].some(
                (done) => done?.by?.id === user.id,
            );

        const stepButton = (
            name: StepAction,
            variant: 'default' | 'outline' | 'destructive-soft' = 'default',
        ) => (
            <Button
                key={name}
                type="button"
                variant={variant}
                onClick={() => setAction(name)}
            >
                {t(`personal_data.action.${name}`)}
            </Button>
        );

        const downloadButton = (
            kind: 'export' | 'pdf',
            item: PersonalDataRequest,
        ) => (
            <Button
                key={kind}
                type="button"
                variant="secondary"
                disabled={download.isPending}
                onClick={() => download.mutate({ request: item, kind })}
            >
                {t(`personal_data.action.${kind}`)}
            </Button>
        );

        const footer = (item: PersonalDataRequest) => {
            const buttons = [];
            const verified = item.status === 'verified';
            const deleted =
                item.type === 'deletion' && item.status === 'completed';

            if (canProcess) {
                if (isOpen(item)) {
                    buttons.push(stepButton('reject', 'destructive-soft'));
                }
                if (
                    item.notification_state !== 'recorded' &&
                    (item.status === 'rejected' ||
                        (item.type === 'deletion' &&
                            item.status !== 'received'))
                ) {
                    buttons.push(stepButton('notify', 'outline'));
                }
                if (item.status === 'received') {
                    buttons.push(stepButton('verify'));
                }
                if (verified && item.type === 'access') {
                    buttons.push(downloadButton('export', item));
                }
                if (
                    verified &&
                    (item.type === 'correction' ||
                        (item.type === 'access' && item.steps.exported))
                ) {
                    buttons.push(stepButton('complete'));
                }
            }

            if (recordPath && verified) {
                buttons.push(
                    <Button key="record" asChild variant="secondary">
                        <Link to={recordPath}>
                            {t('personal_data.action.open_record')}
                        </Link>
                    </Button>,
                );
            }

            if (canApprove && item.type === 'deletion') {
                if (verified && !handledByMe && holds.length === 0) {
                    buttons.push(stepButton('approve'));
                }
                if (item.status === 'approved' && holds.length === 0) {
                    buttons.push(
                        <Button
                            key="execute"
                            type="button"
                            variant="destructive-soft"
                            onClick={() => setConfirmExecute(true)}
                        >
                            {t('personal_data.action.execute')}
                        </Button>,
                    );
                }
                if (deleted && item.has_pending_files) {
                    buttons.push(
                        <Button
                            key="retry"
                            type="button"
                            variant="outline"
                            disabled={execute.isPending}
                            onClick={() => execute.mutate(item.ulid)}
                        >
                            {t('personal_data.action.retry_files')}
                        </Button>,
                    );
                }
            }

            if (deleted) {
                buttons.push(downloadButton('pdf', item));
            }

            return buttons.length > 0 ? buttons : undefined;
        };

        return (
            <>
                <ViewModalShell
                    open
                    onClose={onClose}
                    title={request?.request_number ?? t('personal_data.title')}
                    description={t('personal_data.detail.description')}
                    contentClassName="sm:max-w-3xl"
                    footer={request ? footer(request) : undefined}
                >
                    <FinanceDetailState
                        query={query}
                        errorMessage={t('personal_data.load_error')}
                    >
                        {(item) => (
                            <div className="space-y-5">
                                {holds.length > 0 ? (
                                    <PageBanner
                                        tone="warning"
                                        title={t(
                                            'personal_data.preview.blocked',
                                        )}
                                    >
                                        {holds
                                            .map((hold) => hold.message)
                                            .join(', ')}
                                    </PageBanner>
                                ) : null}
                                {canApprove &&
                                handledByMe &&
                                item.type === 'deletion' &&
                                item.status === 'verified' ? (
                                    <PageBanner
                                        title={t(
                                            'personal_data.error.second_person_required',
                                        )}
                                    />
                                ) : null}
                                {item.has_pending_files ? (
                                    <PageBanner
                                        tone="warning"
                                        title={t(
                                            'personal_data.detail.pending_files',
                                        )}
                                    />
                                ) : null}
                                <RequestFields request={item} />
                                <RequestSteps request={item} />
                                {previewActive && preview.isError ? (
                                    <p
                                        role="alert"
                                        className="text-sm text-destructive-foreground"
                                    >
                                        {t('personal_data.preview.load_error')}
                                    </p>
                                ) : null}
                                {previewActive && preview.data ? (
                                    <DeletionSummary
                                        summary={preview.data}
                                        done={false}
                                    />
                                ) : null}
                                {item.result ? (
                                    <DeletionSummary
                                        summary={item.result}
                                        done
                                    />
                                ) : null}
                            </div>
                        )}
                    </FinanceDetailState>
                </ViewModalShell>

                {action ? (
                    <PersonalDataRequestStepDialog
                        key={action}
                        action={action}
                        documentsToArchive={
                            preview.data?.documents_to_archive ?? 0
                        }
                        noteRequired={
                            action !== 'complete' ||
                            request?.type === 'correction'
                        }
                        isSaving={step.isPending}
                        onClose={() => setAction(null)}
                        onSubmit={(payload) =>
                            step.mutateAsync({ ulid, action, payload })
                        }
                    />
                ) : null}

                <StatusActionDialog
                    config={
                        confirmExecute
                            ? {
                                  action: 'execute',
                                  label: t('personal_data.action.execute'),
                                  title: t('personal_data.execute.title'),
                                  description: t(
                                      'personal_data.execute.description',
                                  ),
                                  confirmLabel: t(
                                      'personal_data.action.execute',
                                  ),
                              }
                            : undefined
                    }
                    processing={execute.isPending}
                    processingLabel={t('common.saving')}
                    onConfirm={() =>
                        execute.mutate(ulid, {
                            onSettled: () => setConfirmExecute(false),
                        })
                    }
                    onCancel={() => setConfirmExecute(false)}
                />
            </>
        );
    },
);
