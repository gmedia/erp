'use client';

import { useMemo, useState } from 'react';
import { Link } from 'react-router-dom';

import { CrmPageShell } from '@/components/crm/CrmPageShell';
import { ConversationList } from '@/components/omnichannel/ConversationList';
import { ConversationThread } from '@/components/omnichannel/ConversationThread';
import { LinkEntityDialog } from '@/components/omnichannel/LinkEntityDialog';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/contexts/i18n-context';
import { useCrudFilters } from '@/hooks/useCrudFilters';
import {
    useOmnichannelChannels,
    useOmnichannelConversation,
    useOmnichannelConversations,
    useOmnichannelMessages,
    useSendOmnichannelMessage,
    useUpdateOmnichannelConversation,
} from '@/hooks/useOmnichannel';
import { usePermissions } from '@/hooks/usePermissions';
import { cn } from '@/lib/utils';
import { Inbox } from 'lucide-react';

export default function CrmInboxPage() {
    const { t } = useTranslation();
    const { can } = usePermissions();

    const [selectedUlid, setSelectedUlid] = useState<string | null>(null);
    const [linkOpen, setLinkOpen] = useState(false);

    const { filters, pagination, handleFilterChange, handlePageChange } =
        useCrudFilters({
            initialFilters: {
                search: '',
                status: '',
                channel: '',
                assigned_user_id: '',
            },
        });

    const conversationParams = useMemo(
        () => ({
            page: pagination.page,
            per_page: pagination.per_page,
            status: filters.status || undefined,
            channel: filters.channel || undefined,
            assigned_user_id: filters.assigned_user_id || undefined,
            q: filters.search || undefined,
        }),
        [filters, pagination],
    );

    const conversationsQuery = useOmnichannelConversations(conversationParams);
    const channelsQuery = useOmnichannelChannels({
        page: 1,
        per_page: 100,
    });

    const conversationDetailQuery = useOmnichannelConversation(selectedUlid);
    const messagesQuery = useOmnichannelMessages(selectedUlid);

    const updateConversation = useUpdateOmnichannelConversation();
    const sendMessage = useSendOmnichannelMessage();

    const conversations = conversationsQuery.data?.data ?? [];
    const channels = channelsQuery.data?.data ?? [];

    const selectedConversation =
        conversationDetailQuery.data ??
        conversations.find(
            (conversation) => conversation.ulid === selectedUlid,
        ) ??
        null;

    const meta = conversationsQuery.data?.meta ?? {
        current_page: pagination.page,
        per_page: pagination.per_page,
        total: 0,
        last_page: 1,
        from: 0,
        to: 0,
    };

    const canEdit = can('omnichannel_inbox.edit');
    const canReply = can('omnichannel_inbox.create');
    const canViewUsers = can('user');

    const handleUpdate = (payload: Record<string, unknown>) => {
        if (!selectedConversation) {
            return;
        }

        updateConversation.mutate({
            ulid: selectedConversation.ulid,
            payload,
        });
    };

    const handleSend = async (body: string): Promise<boolean> => {
        if (!selectedConversation) {
            return false;
        }

        try {
            await sendMessage.mutateAsync({
                ulid: selectedConversation.ulid,
                body,
            });

            return true;
        } catch {
            return false;
        }
    };

    return (
        <CrmPageShell
            title={{
                key: 'page.omnichannel_inbox.title',
                fallback: 'Omnichannel Inbox',
            }}
            description={{
                key: 'page.omnichannel_inbox.description',
                fallback:
                    'Handle WhatsApp and email conversations with customers and link them to CRM records.',
            }}
            breadcrumbs={[
                { title: 'CRM', href: '#' },
                {
                    title: t('page.omnichannel_inbox.title'),
                    href: '/crm/inbox',
                },
            ]}
            actions={
                <div className="flex w-full justify-end sm:w-auto">
                    <Button variant="secondary" className="max-md:h-11" asChild>
                        <Link to="/settings/omnichannel-channels">
                            {t('page.omnichannel_inbox.channel_settings')}
                        </Link>
                    </Button>
                </div>
            }
        >
            <div className="grid grid-cols-1 gap-3 lg:min-h-[70vh] lg:grid-cols-[24rem_minmax(0,1fr)]">
                <section
                    className={cn(
                        'min-h-0 min-w-0 flex-col rounded-xl bg-card p-3',
                        selectedConversation ? 'hidden lg:flex' : 'flex',
                    )}
                >
                    <ConversationList
                        conversations={conversations}
                        meta={meta}
                        isLoading={conversationsQuery.isLoading}
                        isError={conversationsQuery.isError}
                        selectedUlid={selectedUlid}
                        filters={{
                            search: filters.search,
                            status: filters.status,
                            channel: filters.channel,
                            assigned_user_id: filters.assigned_user_id,
                        }}
                        channels={channels}
                        canFilterAssigned={canViewUsers}
                        onSelect={(conversation) =>
                            setSelectedUlid(conversation.ulid)
                        }
                        onFiltersChange={handleFilterChange}
                        onPageChange={handlePageChange}
                        onRetry={() => void conversationsQuery.refetch()}
                    />
                </section>

                <section
                    className={cn(
                        'min-h-0 min-w-0 flex-col rounded-xl bg-card p-4',
                        selectedConversation ? 'flex' : 'hidden lg:flex',
                    )}
                >
                    {selectedConversation ? (
                        <ConversationThread
                            conversation={selectedConversation}
                            messages={messagesQuery.data?.data ?? []}
                            messagesLoading={messagesQuery.isLoading}
                            messagesError={messagesQuery.isError}
                            canEdit={canEdit}
                            canReply={canReply}
                            canViewUsers={canViewUsers}
                            isUpdating={updateConversation.isPending}
                            isSending={sendMessage.isPending}
                            onUpdate={handleUpdate}
                            onSend={handleSend}
                            onOpenLink={() => setLinkOpen(true)}
                            onRetryMessages={() => void messagesQuery.refetch()}
                            onBack={() => setSelectedUlid(null)}
                        />
                    ) : (
                        <div className="flex h-full min-h-[20rem] flex-col items-center justify-center gap-2 p-6 text-center">
                            <Inbox
                                className="size-8 text-muted-foreground"
                                aria-hidden="true"
                            />
                            <p className="text-sm font-medium">
                                {t('page.omnichannel_inbox.empty_thread')}
                            </p>
                            <p className="max-w-md text-xs text-muted-foreground">
                                {t('page.omnichannel_inbox.empty_thread_hint')}
                            </p>
                        </div>
                    )}
                </section>
            </div>

            {linkOpen && selectedConversation && (
                <LinkEntityDialog
                    open={linkOpen}
                    onOpenChange={setLinkOpen}
                    conversation={selectedConversation}
                    isLoading={updateConversation.isPending}
                    onSubmit={(payload) => {
                        updateConversation.mutate(
                            {
                                ulid: selectedConversation.ulid,
                                payload,
                                successMessageKey:
                                    'page.omnichannel_inbox.link_saved',
                            },
                            {
                                onSuccess: () => setLinkOpen(false),
                            },
                        );
                    }}
                />
            )}
        </CrmPageShell>
    );
}
