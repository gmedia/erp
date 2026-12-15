'use client';

import type {
    OmnichannelChannel,
    OmnichannelConversation,
    OmnichannelMessage,
    OmnichannelPaginatedResponse,
} from '@/components/omnichannel/omnichannel-helpers';
import { useTranslation } from '@/contexts/i18n-context';
import axios from '@/lib/axios';
import { handleApiError } from '@/utils/errorHandling';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';

export const OMNICHANNEL_CONVERSATIONS_KEY = 'omnichannel-conversations';
export const OMNICHANNEL_CONVERSATION_KEY = 'omnichannel-conversation';
export const OMNICHANNEL_MESSAGES_KEY = 'omnichannel-messages';
export const OMNICHANNEL_CHANNELS_KEY = 'omnichannel-channels';

export type OmnichannelConversationQuery = {
    page: number;
    per_page: number;
    status?: string;
    channel?: string;
    assigned_user_id?: string;
    q?: string;
};

export type OmnichannelChannelQuery = {
    page: number;
    per_page: number;
    q?: string;
    channel_type?: string;
    is_active?: string;
};

export function useOmnichannelConversations(
    params: OmnichannelConversationQuery,
    enabled = true,
) {
    return useQuery<OmnichannelPaginatedResponse<OmnichannelConversation>>({
        queryKey: [OMNICHANNEL_CONVERSATIONS_KEY, params],
        enabled,
        queryFn: async () => {
            const { data } = await axios.get('/api/omnichannel/conversations', {
                params,
            });

            return data as OmnichannelPaginatedResponse<OmnichannelConversation>;
        },
    });
}

export function useOmnichannelConversation(ulid: string | null) {
    return useQuery<OmnichannelConversation>({
        queryKey: [OMNICHANNEL_CONVERSATION_KEY, ulid],
        enabled: Boolean(ulid),
        queryFn: async () => {
            const { data } = await axios.get(
                `/api/omnichannel/conversations/${ulid}`,
            );

            return (data as { data: OmnichannelConversation }).data;
        },
    });
}

export function useOmnichannelMessages(ulid: string | null) {
    return useQuery<OmnichannelPaginatedResponse<OmnichannelMessage>>({
        queryKey: [OMNICHANNEL_MESSAGES_KEY, ulid],
        enabled: Boolean(ulid),
        queryFn: async () => {
            const { data } = await axios.get(
                `/api/omnichannel/conversations/${ulid}/messages`,
                { params: { per_page: 100 } },
            );

            return data as OmnichannelPaginatedResponse<OmnichannelMessage>;
        },
    });
}

export function useOmnichannelChannels(
    params: OmnichannelChannelQuery,
    enabled = true,
) {
    return useQuery<OmnichannelPaginatedResponse<OmnichannelChannel>>({
        queryKey: [OMNICHANNEL_CHANNELS_KEY, params],
        enabled,
        queryFn: async () => {
            const { data } = await axios.get('/api/omnichannel/channels', {
                params,
            });

            return data as OmnichannelPaginatedResponse<OmnichannelChannel>;
        },
    });
}

type UpdateConversationVariables = {
    ulid: string;
    payload: Record<string, unknown>;
    successMessageKey?: string;
};

export function useUpdateOmnichannelConversation() {
    const queryClient = useQueryClient();
    const { t } = useTranslation();

    return useMutation({
        mutationFn: async ({ ulid, payload }: UpdateConversationVariables) => {
            const { data } = await axios.patch(
                `/api/omnichannel/conversations/${ulid}`,
                payload,
            );

            return (data as { data: OmnichannelConversation }).data;
        },
        onSuccess: (conversation, variables) => {
            toast.success(
                t(
                    variables.successMessageKey ??
                        'page.omnichannel_inbox.conversation_updated',
                ),
            );
            void queryClient.invalidateQueries({
                queryKey: [OMNICHANNEL_CONVERSATIONS_KEY],
            });
            void queryClient.invalidateQueries({
                queryKey: [OMNICHANNEL_CONVERSATION_KEY, conversation.ulid],
            });
        },
        onError: (error) => {
            handleApiError(
                error,
                t('page.omnichannel_inbox.conversation_update_failed'),
            );
        },
    });
}

type SendMessageVariables = {
    ulid: string;
    body: string;
};

export function useSendOmnichannelMessage() {
    const queryClient = useQueryClient();
    const { t } = useTranslation();

    return useMutation({
        mutationFn: async ({ ulid, body }: SendMessageVariables) => {
            const { data } = await axios.post(
                `/api/omnichannel/conversations/${ulid}/messages`,
                { body },
            );

            return (data as { data: OmnichannelMessage }).data;
        },
        onSuccess: (_message, variables) => {
            toast.success(t('page.omnichannel_inbox.reply_sent'));
            void queryClient.invalidateQueries({
                queryKey: [OMNICHANNEL_MESSAGES_KEY, variables.ulid],
            });
            void queryClient.invalidateQueries({
                queryKey: [OMNICHANNEL_CONVERSATION_KEY, variables.ulid],
            });
            void queryClient.invalidateQueries({
                queryKey: [OMNICHANNEL_CONVERSATIONS_KEY],
            });
        },
        onError: (error) => {
            handleApiError(error, t('page.omnichannel_inbox.reply_failed'));
        },
    });
}

type SaveChannelVariables = {
    ulid?: string;
    payload: Record<string, unknown>;
};

export function useSaveOmnichannelChannel(onSaved?: () => void) {
    const queryClient = useQueryClient();
    const { t } = useTranslation();

    return useMutation({
        mutationFn: async ({ ulid, payload }: SaveChannelVariables) => {
            const response = ulid
                ? await axios.put(`/api/omnichannel/channels/${ulid}`, payload)
                : await axios.post('/api/omnichannel/channels', payload);

            return (response.data as { data: OmnichannelChannel }).data;
        },
        onSuccess: (_channel, variables) => {
            toast.success(
                t(
                    variables.ulid
                        ? 'page.omnichannel_channels.updated_success'
                        : 'page.omnichannel_channels.created_success',
                ),
            );
            void queryClient.invalidateQueries({
                queryKey: [OMNICHANNEL_CHANNELS_KEY],
            });
            onSaved?.();
        },
        onError: (error) => {
            handleApiError(error, t('page.omnichannel_channels.save_failed'));
        },
    });
}

export function useDeleteOmnichannelChannel(onDeleted?: () => void) {
    const queryClient = useQueryClient();
    const { t } = useTranslation();

    return useMutation({
        mutationFn: async (ulid: string) => {
            await axios.delete(`/api/omnichannel/channels/${ulid}`);
        },
        onSuccess: () => {
            toast.success(t('page.omnichannel_channels.deleted_success'));
            void queryClient.invalidateQueries({
                queryKey: [OMNICHANNEL_CHANNELS_KEY],
            });
            onDeleted?.();
        },
        onError: (error) => {
            handleApiError(error, t('page.omnichannel_channels.delete_failed'));
        },
    });
}

export function useTestOmnichannelConnection() {
    const { t } = useTranslation();

    return useMutation({
        mutationFn: async (ulid: string) => {
            const { data } = await axios.post(
                `/api/omnichannel/channels/${ulid}/test-connection`,
            );

            return Boolean(
                (data as { data?: { connected?: boolean } }).data?.connected,
            );
        },
        onSuccess: (connected) => {
            if (connected) {
                toast.success(
                    t('page.omnichannel_channels.test_connection_success'),
                );
            } else {
                toast.error(
                    t('page.omnichannel_channels.test_connection_failed'),
                );
            }
        },
        onError: (error) => {
            handleApiError(
                error,
                t('page.omnichannel_channels.test_connection_error'),
            );
        },
    });
}
