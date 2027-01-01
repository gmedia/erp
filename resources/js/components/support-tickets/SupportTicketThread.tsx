'use client';

import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';
import { formatDateTime } from '@/utils/formatters';
import { Lock, MessageSquare } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import type { SupportTicketComment } from './types';

function CommentItem({ comment }: Readonly<{ comment: SupportTicketComment }>) {
    const { t } = useTranslation();

    return (
        <div
            className={
                comment.is_internal
                    ? 'rounded-lg border border-warning/30 bg-warning-soft/50 p-3'
                    : 'rounded-lg border border-border bg-card p-3'
            }
        >
            <div className="mb-1.5 flex flex-wrap items-center justify-between gap-2">
                <div className="flex flex-wrap items-center gap-2">
                    <span className="text-sm font-medium text-foreground">
                        {comment.author_name ??
                            t(
                                `support_tickets.comment.author_${comment.author_type}`,
                            )}
                    </span>
                    <Badge
                        variant={
                            comment.author_type === 'customer'
                                ? 'neutral'
                                : 'info'
                        }
                    >
                        {t(
                            `support_tickets.comment.author_${comment.author_type}`,
                        )}
                    </Badge>
                    <Badge
                        variant={comment.is_internal ? 'warning' : 'outline'}
                    >
                        {comment.is_internal
                            ? t('support_tickets.comment.internal_badge')
                            : t('support_tickets.comment.public_badge')}
                    </Badge>
                </div>
                {comment.created_at ? (
                    <span className="text-xs text-muted-foreground">
                        {formatDateTime(comment.created_at)}
                    </span>
                ) : null}
            </div>
            <p className="text-sm whitespace-pre-wrap text-foreground">
                {comment.body}
            </p>
        </div>
    );
}

export function SupportTicketThread({
    comments,
    canReply,
    isClosed,
    isSubmitting,
    onSubmitComment,
}: Readonly<{
    comments: SupportTicketComment[];
    canReply: boolean;
    isClosed: boolean;
    isSubmitting: boolean;
    onSubmitComment: (payload: {
        body: string;
        is_internal: boolean;
    }) => Promise<unknown>;
}>) {
    const { t } = useTranslation();
    const [body, setBody] = useState('');
    const [isInternal, setIsInternal] = useState(false);

    const publicComments = comments.filter((comment) => !comment.is_internal);
    const internalNotes = comments.filter((comment) => comment.is_internal);

    const handleSubmit = async (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        const trimmed = body.trim();
        if (!trimmed || isSubmitting) {
            return;
        }

        setBody('');

        try {
            await onSubmitComment({ body: trimmed, is_internal: isInternal });
        } catch {
            setBody((current) => (current ? current : trimmed));
        }
    };

    return (
        <div className="space-y-4">
            <Card>
                <CardHeader className="pb-3">
                    <CardTitle className="flex items-center gap-2 text-base">
                        <MessageSquare className="size-4 text-muted-foreground" />
                        {t('support_tickets.thread.customer_title')}
                        <Badge variant="secondary">
                            {publicComments.length}
                        </Badge>
                    </CardTitle>
                </CardHeader>
                <CardContent className="space-y-3">
                    {publicComments.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            {t('support_tickets.thread.customer_empty')}
                        </p>
                    ) : (
                        publicComments.map((comment) => (
                            <CommentItem key={comment.ulid} comment={comment} />
                        ))
                    )}
                </CardContent>
            </Card>

            <Card className="border-warning/30">
                <CardHeader className="pb-3">
                    <CardTitle className="flex items-center gap-2 text-base">
                        <Lock className="size-4 text-warning" />
                        {t('support_tickets.thread.internal_title')}
                        <Badge variant="warning">{internalNotes.length}</Badge>
                    </CardTitle>
                </CardHeader>
                <CardContent className="space-y-3">
                    {internalNotes.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            {t('support_tickets.thread.internal_empty')}
                        </p>
                    ) : (
                        internalNotes.map((comment) => (
                            <CommentItem key={comment.ulid} comment={comment} />
                        ))
                    )}
                </CardContent>
            </Card>

            {canReply && !isClosed ? (
                <Card>
                    <CardContent className="pt-4">
                        <form className="space-y-3" onSubmit={handleSubmit}>
                            <div className="space-y-1.5">
                                <Label htmlFor="ticket-comment-body">
                                    {t('support_tickets.comment.body_label')}
                                </Label>
                                <Textarea
                                    id="ticket-comment-body"
                                    value={body}
                                    onChange={(event) =>
                                        setBody(event.target.value)
                                    }
                                    placeholder={t(
                                        'support_tickets.comment.body_placeholder',
                                    )}
                                    rows={3}
                                    maxLength={5000}
                                />
                            </div>
                            <div className="flex flex-wrap items-center justify-between gap-3">
                                <div className="space-y-1">
                                    <div className="flex items-center gap-2">
                                        <Checkbox
                                            id="ticket-comment-internal"
                                            checked={isInternal}
                                            onCheckedChange={(checked) =>
                                                setIsInternal(checked === true)
                                            }
                                        />
                                        <Label
                                            htmlFor="ticket-comment-internal"
                                            className="cursor-pointer font-normal"
                                        >
                                            {t(
                                                'support_tickets.comment.internal_toggle',
                                            )}
                                        </Label>
                                    </div>
                                    {isInternal ? (
                                        <p className="text-xs text-muted-foreground">
                                            {t(
                                                'support_tickets.comment.internal_hint',
                                            )}
                                        </p>
                                    ) : null}
                                </div>
                                <Button
                                    type="submit"
                                    disabled={!body.trim() || isSubmitting}
                                    variant={
                                        isInternal ? 'secondary' : 'default'
                                    }
                                >
                                    {isInternal
                                        ? t(
                                              'support_tickets.comment.submit_internal',
                                          )
                                        : t(
                                              'support_tickets.comment.submit_reply',
                                          )}
                                </Button>
                            </div>
                        </form>
                    </CardContent>
                </Card>
            ) : null}
        </div>
    );
}
