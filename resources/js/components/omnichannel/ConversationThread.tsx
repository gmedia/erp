'use client';

import { useEffect, useState } from 'react';

import { AsyncSelect } from '@/components/common/AsyncSelect';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { ScrollArea } from '@/components/ui/scroll-area';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Skeleton } from '@/components/ui/skeleton';
import { Textarea } from '@/components/ui/textarea';
import { useTranslation } from '@/contexts/i18n-context';
import { cn } from '@/lib/utils';
import { formatDateTime } from '@/utils/formatters';
import { ArrowLeft } from 'lucide-react';

import {
    conversationDisplayName,
    OMNICHANNEL_STATUSES,
    omnichannelChannelTypeKey,
    omnichannelStatusKey,
    omnichannelStatusVariant,
    type OmnichannelConversation,
    type OmnichannelMessage,
} from './omnichannel-helpers';

const UNASSIGNED_VALUE = 'unassigned';
const MESSAGE_SKELETON_KEYS = ['inbound', 'outbound', 'inbound'] as const;

type UserOption = { id: number; name: string };

type ConversationThreadProps = {
    conversation: OmnichannelConversation;
    messages: OmnichannelMessage[];
    messagesLoading: boolean;
    messagesError?: boolean;
    canEdit: boolean;
    canReply: boolean;
    canViewUsers: boolean;
    isUpdating: boolean;
    isSending: boolean;
    onUpdate: (payload: Record<string, unknown>) => void;
    onSend: (body: string) => Promise<boolean>;
    onOpenLink: () => void;
    onRetryMessages?: () => void;
    onBack?: () => void;
};

export function ConversationThread({
    conversation,
    messages,
    messagesLoading,
    messagesError = false,
    canEdit,
    canReply,
    canViewUsers,
    isUpdating,
    isSending,
    onUpdate,
    onSend,
    onOpenLink,
    onRetryMessages,
    onBack,
}: Readonly<ConversationThreadProps>) {
    const { t } = useTranslation();
    const [replyBody, setReplyBody] = useState('');

    useEffect(() => {
        setReplyBody('');
    }, [conversation.ulid]);

    const displayName = conversationDisplayName(conversation);

    const linkedRecords = [
        conversation.lead && {
            key: 'lead',
            label: t('page.omnichannel_inbox.link_lead'),
            value: [
                conversation.lead.lead_number,
                conversation.lead.company_name,
            ]
                .filter(Boolean)
                .join(' — '),
        },
        conversation.opportunity && {
            key: 'opportunity',
            label: t('page.omnichannel_inbox.link_opportunity'),
            value: [
                conversation.opportunity.opportunity_number,
                conversation.opportunity.title,
            ]
                .filter(Boolean)
                .join(' — '),
        },
        conversation.customer && {
            key: 'customer',
            label: t('page.omnichannel_inbox.link_customer'),
            value: conversation.customer.name,
        },
    ].filter(Boolean) as Array<{
        key: string;
        label: string;
        value: string;
    }>;

    const handleSend = async () => {
        const body = replyBody.trim();
        if (!body) {
            return;
        }

        const sent = await onSend(body);
        if (sent) {
            setReplyBody('');
        }
    };

    return (
        <div className="flex min-h-[28rem] min-w-0 flex-1 flex-col gap-3">
            {onBack && (
                <Button
                    type="button"
                    variant="secondary"
                    size="sm"
                    className="gap-1.5 self-start max-md:h-11 lg:hidden"
                    onClick={onBack}
                    data-testid="omnichannel-thread-back"
                >
                    <ArrowLeft className="size-3.5" />
                    {t('common.back')}
                </Button>
            )}
            <div className="flex flex-col gap-3">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="min-w-0 space-y-1">
                        <div className="flex flex-wrap items-center gap-2">
                            <h2 className="truncate text-base font-semibold text-foreground">
                                {displayName}
                            </h2>
                            <Badge
                                variant={
                                    conversation.status === 'closed'
                                        ? 'neutral'
                                        : omnichannelStatusVariant(
                                              conversation.status,
                                          )
                                }
                            >
                                {t(omnichannelStatusKey(conversation.status))}
                            </Badge>
                            {conversation.channel && (
                                <Badge variant="outline">
                                    {conversation.channel.name} ·{' '}
                                    {t(
                                        omnichannelChannelTypeKey(
                                            conversation.channel.channel_type,
                                        ),
                                    )}
                                </Badge>
                            )}
                        </div>
                        <p className="text-sm text-muted-foreground">
                            {conversation.contact_handle}
                            {conversation.branch
                                ? ` · ${conversation.branch.name}`
                                : ''}
                        </p>
                    </div>
                    {canEdit && (
                        <Button
                            type="button"
                            variant="secondary"
                            className="max-md:h-11"
                            onClick={onOpenLink}
                        >
                            {t('page.omnichannel_inbox.link_crm')}
                        </Button>
                    )}
                </div>

                <div className="flex flex-wrap items-end gap-3">
                    {canEdit ? (
                        <div className="grid min-w-0 gap-1 max-md:w-full sm:min-w-[10rem]">
                            <Label
                                htmlFor="omnichannel-status"
                                className="text-xs font-medium text-muted-foreground"
                            >
                                {t('page.omnichannel_inbox.status_label')}
                            </Label>
                            <Select
                                value={conversation.status}
                                onValueChange={(value) =>
                                    onUpdate({ status: value })
                                }
                                disabled={isUpdating}
                            >
                                <SelectTrigger
                                    id="omnichannel-status"
                                    aria-label={t(
                                        'page.omnichannel_inbox.status_label',
                                    )}
                                    className="max-md:h-11"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {OMNICHANNEL_STATUSES.map((status) => (
                                        <SelectItem key={status} value={status}>
                                            {t(omnichannelStatusKey(status))}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                    ) : (
                        <p className="text-sm text-muted-foreground">
                            {t('page.omnichannel_inbox.assignee_label')}:{' '}
                            {conversation.assignee?.name ??
                                t('page.omnichannel_inbox.unassigned')}
                        </p>
                    )}

                    {canEdit && canViewUsers && (
                        <div className="grid min-w-0 gap-1 max-md:w-full sm:min-w-[12rem]">
                            <Label className="text-xs font-medium text-muted-foreground">
                                {t('page.omnichannel_inbox.assignee_label')}
                            </Label>
                            <AsyncSelect<UserOption>
                                value={
                                    conversation.assigned_user_id
                                        ? String(conversation.assigned_user_id)
                                        : UNASSIGNED_VALUE
                                }
                                onValueChange={(value) =>
                                    onUpdate({
                                        assigned_user_id:
                                            value === UNASSIGNED_VALUE
                                                ? null
                                                : Number(value),
                                    })
                                }
                                url="/api/users"
                                label={t(
                                    'page.omnichannel_inbox.assignee_label',
                                )}
                                leadingOption={{
                                    value: UNASSIGNED_VALUE,
                                    label: t(
                                        'page.omnichannel_inbox.unassigned',
                                    ),
                                }}
                                initialLabel={conversation.assignee?.name}
                                labelFn={(user) => user.name}
                                valueFn={(user) => String(user.id)}
                                disabled={isUpdating}
                                className="max-md:h-11"
                            />
                        </div>
                    )}
                </div>

                {linkedRecords.length > 0 && (
                    <div className="flex flex-wrap items-center gap-2">
                        <span className="text-xs text-muted-foreground">
                            {t('page.omnichannel_inbox.linked_records')}:
                        </span>
                        {linkedRecords.map((record) => (
                            <Badge key={record.key} variant="outline">
                                {record.label}: {record.value}
                            </Badge>
                        ))}
                    </div>
                )}
            </div>

            <ScrollArea className="min-h-0 flex-1">
                <div className="p-3">
                    {messagesLoading ? (
                        <div
                            className="flex flex-col gap-3"
                            aria-label={t('common.loading')}
                        >
                            {MESSAGE_SKELETON_KEYS.map((key, index) => (
                                <Skeleton
                                    key={`${key}-${index}`}
                                    className={cn(
                                        'h-16 w-2/3 rounded-lg',
                                        key === 'outbound' && 'ml-auto',
                                    )}
                                />
                            ))}
                        </div>
                    ) : messagesError ? (
                        <div className="flex flex-col items-center gap-2 py-8 text-center">
                            <p className="text-sm text-muted-foreground">
                                {t(
                                    'page.omnichannel_inbox.messages_load_failed',
                                )}
                            </p>
                            {onRetryMessages && (
                                <Button
                                    type="button"
                                    variant="secondary"
                                    size="sm"
                                    className="max-md:h-11"
                                    onClick={onRetryMessages}
                                >
                                    {t('common.retry')}
                                </Button>
                            )}
                        </div>
                    ) : messages.length === 0 ? (
                        <p className="py-8 text-center text-sm text-muted-foreground">
                            {t('page.omnichannel_inbox.no_messages')}
                        </p>
                    ) : (
                        <div className="flex flex-col gap-2">
                            {messages.map((message) => {
                                const isOutbound =
                                    message.direction === 'outbound';

                                return (
                                    <div
                                        key={message.ulid}
                                        className={cn(
                                            'flex',
                                            isOutbound
                                                ? 'justify-end'
                                                : 'justify-start',
                                        )}
                                    >
                                        <div
                                            className={cn(
                                                'max-w-[80%] rounded-lg px-3 py-2 text-sm',
                                                isOutbound
                                                    ? 'bg-primary text-primary-foreground'
                                                    : 'bg-secondary text-secondary-foreground',
                                            )}
                                        >
                                            <div className="mb-1 flex flex-wrap items-center gap-1 text-xs opacity-80">
                                                <span className="font-medium">
                                                    {message.sender_name ??
                                                        t(
                                                            isOutbound
                                                                ? 'page.omnichannel_inbox.outbound'
                                                                : 'page.omnichannel_inbox.inbound',
                                                        )}
                                                </span>
                                                <span>
                                                    ·{' '}
                                                    {message.sent_at
                                                        ? formatDateTime(
                                                              message.sent_at,
                                                          )
                                                        : '-'}
                                                </span>
                                                {message.pii_redacted && (
                                                    <Badge variant="warning">
                                                        {t(
                                                            'page.omnichannel_inbox.pii_redacted',
                                                        )}
                                                    </Badge>
                                                )}
                                            </div>
                                            <p className="break-words whitespace-pre-wrap">
                                                {message.body}
                                            </p>
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    )}
                </div>
            </ScrollArea>

            {canReply && (
                <form
                    className="flex flex-col gap-2"
                    onSubmit={(event) => {
                        event.preventDefault();
                        void handleSend();
                    }}
                >
                    <Textarea
                        value={replyBody}
                        onChange={(event) => setReplyBody(event.target.value)}
                        placeholder={t(
                            'page.omnichannel_inbox.reply_placeholder',
                        )}
                        aria-label={t(
                            'page.omnichannel_inbox.reply_placeholder',
                        )}
                        rows={3}
                        disabled={isSending}
                        className="resize-none"
                    />
                    <div className="flex justify-end">
                        <Button
                            type="submit"
                            className="max-md:h-11"
                            disabled={isSending || replyBody.trim() === ''}
                        >
                            {isSending
                                ? t('page.omnichannel_inbox.sending')
                                : t('page.omnichannel_inbox.send')}
                        </Button>
                    </div>
                </form>
            )}
        </div>
    );
}
