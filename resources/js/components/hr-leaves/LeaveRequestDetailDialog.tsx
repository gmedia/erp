'use client';

import {
    StatusActionDialog,
    type StatusActionConfig,
} from '@/components/common/StatusActionDialog';
import { StatusBadgeLabel } from '@/components/common/StatusBadgeLabel';
import { useTranslatableText } from '@/components/common/TranslatedText';
import { ViewField } from '@/components/common/ViewField';
import { ViewModalShell } from '@/components/common/ViewModalShell';
import { Button } from '@/components/ui/button';
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';
import {
    useLeaveRequestActions,
    type LeaveRequestAction,
} from '@/hooks/useLeaveRequestActions';
import axiosInstance from '@/lib/axios';
import { type LeaveRequest } from '@/types/hr-leave';
import { useQueryClient } from '@tanstack/react-query';
import axios from 'axios';
import { memo, useState } from 'react';
import { toast } from 'sonner';
import { hrLeaveLabel } from './hrLeaveColumns';

interface LeaveRequestDetailDialogProps {
    item: LeaveRequest | null;
    open: boolean;
    onClose: () => void;
}

function useLeaveDetailLabels() {
    return {
        requestNumber: useTranslatableText(
            hrLeaveLabel('col_request_number', 'Request No.'),
        ),
        status: useTranslatableText(hrLeaveLabel('col_status', 'Status')),
        employee: useTranslatableText(
            hrLeaveLabel('form_employee', 'Employee'),
        ),
        leaveType: useTranslatableText(
            hrLeaveLabel('form_leave_type', 'Leave type'),
        ),
        startDate: useTranslatableText(
            hrLeaveLabel('form_start_date', 'Start date'),
        ),
        endDate: useTranslatableText(hrLeaveLabel('form_end_date', 'End date')),
        days: useTranslatableText(hrLeaveLabel('col_days', 'Days')),
        reason: useTranslatableText(hrLeaveLabel('form_reason', 'Reason')),
        attachment: useTranslatableText(
            hrLeaveLabel('detail_attachment', 'Attachment'),
        ),
        rejectionReason: useTranslatableText(
            hrLeaveLabel('detail_rejection_reason', 'Rejection reason'),
        ),
    };
}

function LeaveRequestDetailFields({ item }: Readonly<{ item: LeaveRequest }>) {
    const labels = useLeaveDetailLabels();

    return (
        <div className="grid gap-3 sm:grid-cols-2">
            <ViewField
                label={labels.requestNumber}
                value={item.request_number}
            />
            <ViewField
                label={labels.status}
                value={<StatusBadgeLabel status={item.status} />}
            />
            <ViewField
                label={labels.employee}
                value={item.employee?.name ?? '-'}
            />
            <ViewField
                label={labels.leaveType}
                value={item.leave_type?.name ?? '-'}
            />
            <ViewField label={labels.startDate} value={item.start_date} />
            <ViewField label={labels.endDate} value={item.end_date} />
            <ViewField label={labels.days} value={item.total_days} />
            <ViewField label={labels.reason} value={item.reason} />
            {item.attachment_path ? (
                <ViewField
                    label={labels.attachment}
                    value={
                        item.attachment_path.split('/').pop() ??
                        item.attachment_path
                    }
                />
            ) : null}
            {item.rejection_reason ? (
                <ViewField
                    label={labels.rejectionReason}
                    value={item.rejection_reason}
                />
            ) : null}
        </div>
    );
}

function extractMessage(error: unknown): string | undefined {
    if (!axios.isAxiosError(error)) {
        return undefined;
    }

    return (error.response?.data as { message?: string } | undefined)?.message;
}

function LeaveRequestDetailDialogInner({
    item,
    open,
    onClose,
}: Readonly<LeaveRequestDetailDialogProps>) {
    const { t } = useTranslation();
    const queryClient = useQueryClient();
    const actions = useLeaveRequestActions(() => onClose());
    const title = useTranslatableText(
        hrLeaveLabel('detail_title', 'Leave Request Detail'),
    );
    const [pending, setPending] = useState<
        StatusActionConfig<LeaveRequestAction> | undefined
    >();
    const [reason, setReason] = useState('');
    const [rejecting, setRejecting] = useState(false);

    if (!item) {
        return null;
    }

    const actionButtons = actions.getActions(item);
    const canReject = actions.canReject(item);

    const submitReject = async () => {
        const trimmed = reason.trim();
        if (trimmed === '') {
            return;
        }

        setRejecting(true);
        try {
            await axiosInstance.post(
                `/api/leave-requests/${item.ulid}/reject`,
                { reason: trimmed },
            );
            toast.success(t('page.hr_leaves.status_done'));
            void queryClient.invalidateQueries({
                queryKey: ['leave-requests'],
            });
            void queryClient.invalidateQueries({
                queryKey: ['employee-leave-balances'],
            });
            setReason('');
            onClose();
        } catch (error: unknown) {
            toast.error(
                extractMessage(error) ?? t('page.hr_leaves.status_failed'),
            );
        } finally {
            setRejecting(false);
        }
    };

    return (
        <>
            <ViewModalShell
                open={open}
                onClose={onClose}
                title={title}
                description={item.request_number}
                footer={
                    actionButtons.length > 0 ? (
                        <div className="flex flex-wrap gap-2">
                            {actionButtons.map((config) => (
                                <Button
                                    key={config.action}
                                    variant={
                                        config.action === 'cancel'
                                            ? 'outline'
                                            : 'default'
                                    }
                                    disabled={actions.processing}
                                    onClick={() => setPending(config)}
                                >
                                    {config.label}
                                </Button>
                            ))}
                        </div>
                    ) : undefined
                }
            >
                <LeaveRequestDetailFields item={item} />
                {canReject ? (
                    <div className="grid gap-2">
                        <Textarea
                            value={reason}
                            onChange={(event) => setReason(event.target.value)}
                            maxLength={1000}
                            aria-label={t(
                                'page.hr_leaves.detail_rejection_reason',
                            )}
                            placeholder={t(
                                'page.hr_leaves.detail_rejection_reason',
                            )}
                        />
                        <Button
                            variant="destructive"
                            disabled={rejecting || reason.trim() === ''}
                            onClick={() => void submitReject()}
                        >
                            {rejecting
                                ? t('page.hr_leaves.processing')
                                : t('page.hr_leaves.action_reject')}
                        </Button>
                    </div>
                ) : null}
            </ViewModalShell>

            <StatusActionDialog<LeaveRequestAction>
                config={pending}
                processing={actions.processing}
                processingLabel={actions.processingLabel}
                onConfirm={() => {
                    if (pending) {
                        void actions.run(item, pending.action).then((ok) => {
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

export const LeaveRequestDetailDialog = memo<LeaveRequestDetailDialogProps>(
    function LeaveRequestDetailDialog(props) {
        return (
            <LeaveRequestDetailDialogInner
                key={props.item?.ulid ?? 'none'}
                {...props}
            />
        );
    },
);
