'use client';

import {
    StatusActionDialog,
    type StatusActionConfig,
} from '@/components/common/StatusActionDialog';
import { ViewField } from '@/components/common/ViewField';
import { ViewModalShell } from '@/components/common/ViewModalShell';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import { useEntityStatusAction } from '@/hooks/useEntityStatusAction';
import { useQueryClient } from '@tanstack/react-query';
import { memo, useState, type ReactNode } from 'react';

type EssRequestAction = 'submit' | 'cancel';

/** Aksi pengajuan milik sendiri; endpoint ESS memakai `ulid` (Core Rule 10). */
export interface EssRequestActions {
    endpoint: string;
    queryKey: string;
    status: string;
    ulid: string;
    /** Query lain yang perlu disegarkan setelah aksi (mis. saldo cuti). */
    refreshKeys?: string[];
}

interface EssDetailDialogProps {
    open: boolean;
    onClose: () => void;
    title: string;
    description: string;
    fields: { label: string; value: ReactNode }[];
    request?: EssRequestActions;
}

function EssDetailDialogInner({
    open,
    onClose,
    title,
    description,
    fields,
    request,
}: Readonly<EssDetailDialogProps>) {
    const { t } = useTranslation();
    const queryClient = useQueryClient();
    const [pending, setPending] = useState<
        StatusActionConfig<EssRequestAction> | undefined
    >();
    const { run, processing } = useEntityStatusAction<
        { id: string; ulid: string },
        EssRequestAction
    >({
        endpoint: request?.endpoint ?? '',
        queryKey: request?.queryKey ?? 'ess',
        routeKey: 'ulid',
        successMessages: {
            submit: t('page.hr_ess.status_done'),
            cancel: t('page.hr_ess.status_done'),
        },
        failedMessage: t('page.hr_ess.status_failed'),
        onSuccess: () => {
            for (const key of request?.refreshKeys ?? []) {
                void queryClient.invalidateQueries({ queryKey: [key] });
            }
            onClose();
        },
    });

    const confirmLabel = t('page.hr_ess.confirm_action');
    const actions: StatusActionConfig<EssRequestAction>[] = [];

    if (request?.status === 'draft') {
        actions.push({
            action: 'submit',
            label: t('page.hr_ess.action_submit'),
            title: t('page.hr_ess.confirm_submit_title'),
            description: t('page.hr_ess.confirm_submit_description'),
            confirmLabel,
        });
    }

    if (request?.status === 'draft' || request?.status === 'pending_approval') {
        actions.push({
            action: 'cancel',
            label: t('page.hr_ess.action_cancel'),
            title: t('page.hr_ess.confirm_cancel_title'),
            description: t('page.hr_ess.confirm_cancel_description'),
            confirmLabel,
        });
    }

    return (
        <>
            <ViewModalShell
                open={open}
                onClose={onClose}
                title={title}
                description={description}
                footer={
                    actions.length > 0 ? (
                        <div className="flex flex-wrap gap-2">
                            {actions.map((config) => (
                                <Button
                                    key={config.action}
                                    variant={
                                        config.action === 'cancel'
                                            ? 'outline'
                                            : 'default'
                                    }
                                    disabled={processing}
                                    onClick={() => setPending(config)}
                                >
                                    {config.label}
                                </Button>
                            ))}
                        </div>
                    ) : undefined
                }
            >
                <div className="grid gap-3 sm:grid-cols-2">
                    {fields.map((field) => (
                        <ViewField
                            key={field.label}
                            label={field.label}
                            value={field.value}
                        />
                    ))}
                </div>
            </ViewModalShell>

            <StatusActionDialog<EssRequestAction>
                config={pending}
                processing={processing}
                processingLabel={t('page.hr_ess.processing')}
                onConfirm={() => {
                    if (pending && request) {
                        void run(
                            { id: request.ulid, ulid: request.ulid },
                            pending.action,
                        ).then((ok) => {
                            if (ok) {
                                setPending(undefined);
                            }
                        });
                    }
                }}
                onCancel={() => setPending(undefined)}
            />
        </>
    );
}

/** Dialog detail ESS; `key` mereset state konfirmasi bila item berganti. */
export const EssDetailDialog = memo<EssDetailDialogProps>(
    function EssDetailDialog(props) {
        return (
            <EssDetailDialogInner
                key={props.request?.ulid ?? props.title}
                {...props}
            />
        );
    },
);
