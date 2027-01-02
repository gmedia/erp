'use client';

import { PortalDialogShell } from '@/components/portal/PortalDialogShell';
import { PortalStatusBadge } from '@/components/portal/PortalStatusBadge';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Skeleton } from '@/components/ui/skeleton';
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';
import {
    usePortalAddSupportTicketComment,
    usePortalSupportTicketDetail,
} from '@/hooks/usePortalQueries';
import { parseApiError } from '@/utils/errorHandling';
import { formatDateTime } from '@/utils/formatters';
import { useState, type FormEvent } from 'react';

interface PortalSupportTicketDetailDialogProps {
    ticketUlid: string | null;
    onClose: () => void;
}

/** Detail tiket portal pelanggan: status, percakapan publik, dan balasan pelanggan. */
export function PortalSupportTicketDetailDialog({
    ticketUlid,
    onClose,
}: Readonly<PortalSupportTicketDetailDialogProps>) {
    const { t } = useTranslation();
    const query = usePortalSupportTicketDetail(ticketUlid);
    const addComment = usePortalAddSupportTicketComment();
    const [body, setBody] = useState('');
    const [error, setError] = useState<string | null>(null);
    const ticket = query.data ?? null;

    const close = (): void => {
        setBody('');
        setError(null);
        onClose();
    };

    const submit = async (event: FormEvent<HTMLFormElement>): Promise<void> => {
        event.preventDefault();
        const trimmed = body.trim();

        if (trimmed === '' || ticketUlid === null || addComment.isPending) {
            return;
        }

        setError(null);

        try {
            await addComment.mutateAsync({
                ticketUlid,
                body: trimmed,
            });
            setBody('');
        } catch (mutationError) {
            setError(
                parseApiError(mutationError).message ||
                    t('portal_ui.tickets.reply_failed'),
            );
        }
    };

    return (
        <PortalDialogShell
            open={ticketUlid !== null}
            onClose={close}
            title={ticket?.ticket_number ?? t('portal_ui.tickets.title')}
            description={ticket?.subject}
            testId="portal-ticket-detail-dialog"
            footer={
                <Button type="button" variant="ghost" onClick={close}>
                    {t('common.close')}
                </Button>
            }
        >
            {query.isLoading ? (
                <div className="space-y-2">
                    <Skeleton className="h-20 w-full" />
                    <Skeleton className="h-32 w-full" />
                </div>
            ) : null}

            {query.isError ? (
                <p className="text-sm text-destructive-foreground">
                    {t('portal_ui.tickets.load_failed')}
                </p>
            ) : null}

            {ticket ? (
                <div className="space-y-4 text-sm">
                    <div className="grid grid-cols-2 gap-2 rounded-md border p-3">
                        <span className="text-muted-foreground">
                            {t('portal_ui.tickets.status')}
                        </span>
                        <span className="flex justify-end">
                            <PortalStatusBadge status={ticket.status} />
                        </span>
                        <span className="text-muted-foreground">
                            {t('portal_ui.tickets.category')}
                        </span>
                        <span className="text-right">
                            {t(`portal_ui.tickets.category_${ticket.category}`)}
                        </span>
                        <span className="text-muted-foreground">
                            {t('portal_ui.tickets.priority')}
                        </span>
                        <span className="text-right">
                            {t(`portal_ui.tickets.priority_${ticket.priority}`)}
                        </span>
                        <span className="text-muted-foreground">
                            {t('portal_ui.tickets.updated_at')}
                        </span>
                        <span className="text-right">
                            {formatDateTime(ticket.updated_at, {
                                fallback: '-',
                            })}
                        </span>
                    </div>

                    <section className="space-y-1">
                        <h3 className="text-sm font-semibold">
                            {t('portal_ui.tickets.description')}
                        </h3>
                        <p className="whitespace-pre-wrap">
                            {ticket.description}
                        </p>
                    </section>

                    <section className="space-y-2">
                        <h3 className="text-sm font-semibold">
                            {t('portal_ui.tickets.comments')}
                        </h3>
                        <div
                            data-testid="portal-ticket-comments"
                            className="space-y-2"
                        >
                            {ticket.comments.length === 0 ? (
                                <p className="text-sm text-muted-foreground">
                                    {t('portal_ui.tickets.no_comments')}
                                </p>
                            ) : (
                                ticket.comments.map((comment) => (
                                    <div
                                        key={comment.ulid}
                                        className="rounded-md border border-border bg-card p-3"
                                    >
                                        <div className="mb-1 flex flex-wrap items-center justify-between gap-2">
                                            <span className="text-sm font-medium">
                                                {comment.author_name ??
                                                    t(
                                                        `portal_ui.tickets.author_${comment.author_type}`,
                                                    )}
                                            </span>
                                            {comment.created_at ? (
                                                <span className="text-xs text-muted-foreground">
                                                    {formatDateTime(
                                                        comment.created_at,
                                                    )}
                                                </span>
                                            ) : null}
                                        </div>
                                        <p className="whitespace-pre-wrap">
                                            {comment.body}
                                        </p>
                                    </div>
                                ))
                            )}
                        </div>
                    </section>

                    <form
                        className="space-y-2"
                        onSubmit={(event) => {
                            void submit(event);
                        }}
                    >
                        <Label htmlFor="portal-ticket-reply">
                            {t('portal_ui.tickets.message')}
                        </Label>
                        <Textarea
                            id="portal-ticket-reply"
                            rows={3}
                            maxLength={5000}
                            value={body}
                            onChange={(event) => setBody(event.target.value)}
                            placeholder={t(
                                'portal_ui.tickets.message_placeholder',
                            )}
                        />
                        {error ? (
                            <p
                                role="alert"
                                className="text-sm text-destructive-foreground"
                            >
                                {error}
                            </p>
                        ) : null}
                        <div className="flex justify-end">
                            <Button
                                type="submit"
                                disabled={
                                    body.trim() === '' || addComment.isPending
                                }
                                data-testid="portal-ticket-reply-submit"
                            >
                                {addComment.isPending
                                    ? t('portal_ui.tickets.sending')
                                    : t('portal_ui.tickets.send_reply')}
                            </Button>
                        </div>
                    </form>
                </div>
            ) : null}
        </PortalDialogShell>
    );
}
