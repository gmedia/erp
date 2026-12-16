'use client';

import { useEffect, useState } from 'react';

import { AsyncSelect } from '@/components/common/AsyncSelect';
import { DataTablePagination } from '@/components/common/DataTablePagination';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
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
import { useTranslation } from '@/contexts/i18n-context';
import { cn } from '@/lib/utils';
import { formatDateTime } from '@/utils/formatters';
import { Search } from 'lucide-react';

import {
    conversationDisplayName,
    OMNICHANNEL_STATUSES,
    omnichannelStatusKey,
    omnichannelStatusVariant,
    type OmnichannelChannel,
    type OmnichannelConversation,
    type OmnichannelPaginatedResponse,
} from './omnichannel-helpers';

const ALL_VALUE = 'all';
const LOADING_SKELETON_ROWS = [1, 2, 3, 4] as const;

export type ConversationFilters = {
    search: string;
    status: string;
    channel: string;
    assigned_user_id: string;
};

type ConversationListProps = {
    conversations: OmnichannelConversation[];
    meta: OmnichannelPaginatedResponse<OmnichannelConversation>['meta'];
    isLoading: boolean;
    isError?: boolean;
    selectedUlid: string | null;
    filters: ConversationFilters;
    channels: OmnichannelChannel[];
    canFilterAssigned: boolean;
    onSelect: (conversation: OmnichannelConversation) => void;
    onFiltersChange: (filters: Partial<ConversationFilters>) => void;
    onPageChange: (page: number) => void;
    onPageSizeChange: (perPage: number) => void;
    onRetry?: () => void;
};

type UserOption = { id: number; name: string };

export function ConversationList({
    conversations,
    meta,
    isLoading,
    isError = false,
    selectedUlid,
    filters,
    channels,
    canFilterAssigned,
    onSelect,
    onFiltersChange,
    onPageChange,
    onPageSizeChange,
    onRetry,
}: Readonly<ConversationListProps>) {
    const { t } = useTranslation();
    const [searchValue, setSearchValue] = useState(filters.search);

    useEffect(() => {
        setSearchValue(filters.search);
    }, [filters.search]);

    const submitSearch = () => {
        if (searchValue !== filters.search) {
            onFiltersChange({ search: searchValue });
        }
    };

    const statusValue = filters.status || ALL_VALUE;
    const channelValue = filters.channel || ALL_VALUE;
    const assignedValue = filters.assigned_user_id || ALL_VALUE;

    return (
        <div className="flex min-h-0 flex-1 flex-col gap-3">
            <div className="grid gap-2">
                <div className="relative">
                    <Search
                        className="pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-muted-foreground"
                        aria-hidden="true"
                    />
                    <Input
                        value={searchValue}
                        onChange={(event) => setSearchValue(event.target.value)}
                        onKeyDown={(event) => {
                            if (event.key === 'Enter') {
                                event.preventDefault();
                                submitSearch();
                            }
                        }}
                        placeholder={t(
                            'page.omnichannel_inbox.search_placeholder',
                        )}
                        aria-label={t(
                            'page.omnichannel_inbox.search_placeholder',
                        )}
                        className="rounded-lg pl-8"
                    />
                </div>
                <div className="grid grid-cols-2 gap-2">
                    <div>
                        <Label
                            htmlFor="inbox-filter-status"
                            className="sr-only"
                        >
                            {t('page.omnichannel_inbox.filter_status')}
                        </Label>
                        <Select
                            value={statusValue}
                            onValueChange={(value) =>
                                onFiltersChange({
                                    status: value === ALL_VALUE ? '' : value,
                                })
                            }
                        >
                            <SelectTrigger
                                id="inbox-filter-status"
                                aria-label={t(
                                    'page.omnichannel_inbox.filter_status',
                                )}
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value={ALL_VALUE}>
                                    {t('page.omnichannel_inbox.all_statuses')}
                                </SelectItem>
                                {OMNICHANNEL_STATUSES.map((status) => (
                                    <SelectItem key={status} value={status}>
                                        {t(omnichannelStatusKey(status))}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>
                    <div>
                        <Label
                            htmlFor="inbox-filter-channel"
                            className="sr-only"
                        >
                            {t('page.omnichannel_inbox.filter_channel')}
                        </Label>
                        <Select
                            value={channelValue}
                            onValueChange={(value) =>
                                onFiltersChange({
                                    channel: value === ALL_VALUE ? '' : value,
                                })
                            }
                        >
                            <SelectTrigger
                                id="inbox-filter-channel"
                                aria-label={t(
                                    'page.omnichannel_inbox.filter_channel',
                                )}
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value={ALL_VALUE}>
                                    {t('page.omnichannel_inbox.all_channels')}
                                </SelectItem>
                                {channels.map((channel) => (
                                    <SelectItem
                                        key={channel.ulid}
                                        value={channel.ulid}
                                    >
                                        {channel.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>
                </div>
                {canFilterAssigned && (
                    <div>
                        <Label className="sr-only">
                            {t('page.omnichannel_inbox.filter_assigned')}
                        </Label>
                        <AsyncSelect<UserOption>
                            value={assignedValue}
                            onValueChange={(value) =>
                                onFiltersChange({
                                    assigned_user_id:
                                        value === ALL_VALUE ? '' : value,
                                })
                            }
                            url="/api/users"
                            label={t('page.omnichannel_inbox.filter_assigned')}
                            leadingOption={{
                                value: ALL_VALUE,
                                label: t(
                                    'page.omnichannel_inbox.all_assignees',
                                ),
                            }}
                            labelFn={(user) => user.name}
                            valueFn={(user) => String(user.id)}
                        />
                    </div>
                )}
            </div>

            <ScrollArea className="min-h-0 flex-1">
                {isLoading ? (
                    <div
                        className="flex flex-col gap-2 p-1"
                        aria-label={t('common.loading')}
                    >
                        {LOADING_SKELETON_ROWS.map((row) => (
                            <Skeleton
                                key={row}
                                className="h-16 w-full rounded-lg"
                            />
                        ))}
                    </div>
                ) : isError ? (
                    <div className="flex flex-col items-center gap-2 px-4 py-8 text-center">
                        <p className="text-sm text-muted-foreground">
                            {t('page.omnichannel_inbox.load_failed')}
                        </p>
                        {onRetry && (
                            <Button
                                type="button"
                                variant="secondary"
                                size="sm"
                                onClick={onRetry}
                            >
                                {t('common.retry')}
                            </Button>
                        )}
                    </div>
                ) : conversations.length === 0 ? (
                    <div className="px-4 py-8 text-center text-sm text-muted-foreground">
                        {t('page.omnichannel_inbox.empty_list')}
                    </div>
                ) : (
                    <ul className="flex flex-col gap-1 p-0.5">
                        {conversations.map((conversation) => {
                            const isSelected =
                                conversation.ulid === selectedUlid;
                            const displayName =
                                conversationDisplayName(conversation);

                            return (
                                <li key={conversation.ulid}>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        onClick={() => onSelect(conversation)}
                                        aria-current={
                                            isSelected ? 'true' : undefined
                                        }
                                        className={cn(
                                            'h-auto w-full flex-col items-stretch justify-start gap-1 rounded-lg px-3 py-2.5 text-left font-normal whitespace-normal hover:bg-secondary/60',
                                            isSelected &&
                                                'bg-secondary hover:bg-secondary',
                                        )}
                                    >
                                        <div className="flex w-full items-start justify-between gap-2">
                                            <span className="min-w-0 flex-1 truncate text-sm font-medium text-foreground">
                                                {displayName}
                                            </span>
                                            <div className="flex shrink-0 items-center gap-1.5">
                                                {conversation.unread_count >
                                                    0 && (
                                                    <Badge
                                                        variant="info"
                                                        aria-label={t(
                                                            'page.omnichannel_inbox.unread_badge',
                                                            {
                                                                count: String(
                                                                    conversation.unread_count,
                                                                ),
                                                            },
                                                        )}
                                                    >
                                                        {
                                                            conversation.unread_count
                                                        }
                                                    </Badge>
                                                )}
                                                <span className="text-xs text-muted-foreground tabular-nums">
                                                    {conversation.last_message_at
                                                        ? formatDateTime(
                                                              conversation.last_message_at,
                                                          )
                                                        : '-'}
                                                </span>
                                            </div>
                                        </div>
                                        <div className="flex w-full items-center justify-between gap-2">
                                            <span className="min-w-0 flex-1 truncate text-xs text-muted-foreground">
                                                {conversation.channel?.name ??
                                                    '-'}{' '}
                                                · {conversation.contact_handle}
                                            </span>
                                            <Badge
                                                variant={omnichannelStatusVariant(
                                                    conversation.status,
                                                )}
                                            >
                                                {t(
                                                    omnichannelStatusKey(
                                                        conversation.status,
                                                    ),
                                                )}
                                            </Badge>
                                        </div>
                                        <p className="w-full text-xs text-muted-foreground">
                                            {t(
                                                'page.omnichannel_inbox.messages_count',
                                                {
                                                    count: String(
                                                        conversation.messages_count,
                                                    ),
                                                },
                                            )}
                                        </p>
                                    </Button>
                                </li>
                            );
                        })}
                    </ul>
                )}
            </ScrollArea>

            <DataTablePagination
                pagination={{
                    page: meta.current_page,
                    per_page: meta.per_page,
                    total: meta.total,
                    last_page: meta.last_page,
                    from: meta.from ?? 0,
                    to: meta.to ?? 0,
                }}
                onPageChange={onPageChange}
                onPageSizeChange={onPageSizeChange}
                disabled={isLoading}
            />
        </div>
    );
}
